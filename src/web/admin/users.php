<?php
/**
 * User administration: list, create, and edit users and their roles.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\UserService;
use Lms\CourseService;
use Lms\EnrollmentService;
use Lms\GuacamoleService;
use Lms\LessonService;
use Lms\CertificateService;
use Lms\ForceCompletionService;
use Lms\OidcService;
use Lms\SamlService;
use Lms\Auth;
use Lms\Totp;
use Lms\Qr;
use Lms\Encryption;
use Lms\AuditLog;
use Lms\NotificationService;

$actor = Acl::requirePermission('user.manage');
$actorId = (int) $actor['id'];

// CSV export of all users. Emitted before any page output.
if (($_GET['export'] ?? '') === 'csv') {
    $rows = UserService::listAll();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="users-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents correctly
    fputcsv($out, [
        'Username', 'First name', 'Last name', 'Full name', 'Login email',
        'Personal email', 'Roles', 'Active', 'Auth source', 'SSO link', 'Email verified',
        'Enrolled', 'Last login',
    ]);
    foreach ($rows as $u) {
        fputcsv($out, Security::csvRow([
            $u['username'] ?? '',
            $u['first_name'] ?? '',
            $u['last_name'] ?? '',
            $u['full_name'] ?? '',
            $u['email'] ?? '',
            $u['personal_email'] ?? '',
            $u['roles'] ?? '',
            (int) ($u['is_active'] ?? 0) === 1 ? 'Yes' : 'No',
            $u['auth_source'] ?? '',
            // Set only when SSO is allowed on a password account.
            $u['sso_link'] ?? '',
            (int) ($u['email_verified'] ?? 0) === 1 ? 'Yes' : 'No',
            fmtDateTime($u['created_at'] ?? null, 'Y-m-d H:i'),
            fmtDateTime($u['last_login_at'] ?? null, 'Y-m-d H:i'),
        ]));
    }
    fclose($out);
    exit;
}

// Certificate PDF download: administrators only, audited, and only for a
// certificate the learner could download themselves.
if (($_GET['export'] ?? '') === 'certificate') {
    $certUser   = UserService::getById((int) ($_GET['user_id'] ?? 0));
    $certCourse = CourseService::getById((int) ($_GET['course_id'] ?? 0));
    $completion = ($certUser !== null && $certCourse !== null)
        ? CertificateService::getCompletion((int) $certUser['id'], (int) $certCourse['id']) : null;
    if (!Acl::isAdmin($actorId) || $completion === null
        || !CertificateService::available((int) $certUser['id'], $certCourse)) {
        http_response_code(404);
        exit('No certificate is available for that learner and course.');
    }
    AuditLog::record('certificate_downloaded', $actorId, 'course', (int) $certCourse['id'], 'user=' . (int) $certUser['id']);
    $pdf = CertificateService::renderPdf($certUser, $certCourse, $completion);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="certificate-' . preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $completion['serial']) . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
}

$error = '';
$notice = '';
/** Set only while answering a "show me the secret" post: never carried forward. */
$revealTotp = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    // A delegated user.manage holder may not act on an administrator or on any
    // account that holds more than they do. Checked once here for every action.
    $guardTarget = (int) ($_POST['user_id'] ?? 0);
    if ($guardTarget > 0 && $guardTarget !== $actorId && !Acl::outranks($actorId, $guardTarget)) {
        AuditLog::record('user_admin_action_refused', $actorId, 'user', $guardTarget, $action);
        http_response_code(403);
        exit('That account holds permissions you do not. Only an administrator can change it.');
    }
    if (!Acl::isAdmin($actorId) && Acl::isAdmin((int) ($_POST['user_id'] ?? 0))) {
        AuditLog::record('user_admin_action_refused', $actorId, 'user', (int) ($_POST['user_id'] ?? 0), $action);
        http_response_code(403);
        exit('Only an administrator can change an administrator account.');
    }

    if ($action === 'create_user') {
        $r = UserService::create(
            $actorId,
            (string) ($_POST['username'] ?? ''),
            (string) ($_POST['email'] ?? ''),
            (string) ($_POST['first_name'] ?? ''),
            (string) ($_POST['last_name'] ?? ''),
            (string) ($_POST['password'] ?? ''),
            !empty($_POST['is_active']),
            array_map('intval', (array) ($_POST['roles'] ?? []))
        );
        if ($r['status'] === 'ok') {
            $newId = (int) ($r['id'] ?? 0);
            foreach (array_map('intval', (array) ($_POST['courses'] ?? [])) as $cid) {
                if ($newId > 0 && $cid > 0) {
                    EnrollmentService::enroll($newId, $cid, $actorId);
                }
            }
            $notice = $r['message'];
        } else {
            $error = $r['message'];
        }
    }

    if ($action === 'set_courses') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId > 0) {
            $selected = array_map('intval', (array) ($_POST['courses'] ?? []));
            $current  = EnrollmentService::directCourseIds($targetId);
            foreach (array_diff($selected, $current) as $cid) {
                EnrollmentService::enroll($targetId, (int) $cid, $actorId);
            }
            foreach (array_diff($current, $selected) as $cid) {
                EnrollmentService::drop($targetId, (int) $cid, $actorId);
            }
            // Per-course drip exemption, applied only to enrolled courses.
            $noDrip = array_map('intval', (array) ($_POST['no_drip'] ?? []));
            foreach ($selected as $cid) {
                EnrollmentService::setDripExempt($targetId, (int) $cid, in_array((int) $cid, $noDrip, true), $actorId);
            }
            $notice = 'Course access updated.';
        }
    }

    if ($action === 'set_name') {
        $r = UserService::updateName(
            $actorId,
            (int) ($_POST['user_id'] ?? 0),
            (string) ($_POST['first_name'] ?? ''),
            (string) ($_POST['last_name'] ?? '')
        );
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'set_email') {
        $r = UserService::updateEmail(
            $actorId,
            (int) ($_POST['user_id'] ?? 0),
            (string) ($_POST['email'] ?? '')
        );
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'set_personal_email') {
        // Admins may set duplicates deliberately, so uniqueness is not enforced here.
        $r = UserService::updatePersonalEmail(
            $actorId,
            (int) ($_POST['user_id'] ?? 0),
            (string) ($_POST['personal_email'] ?? ''),
            false
        );
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'set_roles') {
        UserService::setRoles($actorId, (int) ($_POST['user_id'] ?? 0), array_map('intval', (array) ($_POST['roles'] ?? [])));
        $notice = 'Roles updated.';
    }

    if ($action === 'set_active') {
        $targetActive = (int) ($_POST['active'] ?? 0) === 1;
        if ((int) ($_POST['user_id'] ?? 0) === $actorId && !$targetActive) {
            $error = 'You cannot deactivate your own account.';
        } else {
            UserService::setActive($actorId, (int) ($_POST['user_id'] ?? 0), $targetActive);
            $notice = 'Account status updated.';
        }
    }

    if ($action === 'forget_devices') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId > 0) {
            \Lms\RememberDevice::forgetAll($targetId);
            AuditLog::record('remember_device_revoked', $actorId, 'user', $targetId);
            $notice = 'Remembered devices forgotten. They will ask for a password at the next idle timeout.';
        }
    }

    if ($action === 'set_email_verified') {
        UserService::setEmailVerified($actorId, (int) ($_POST['user_id'] ?? 0), (int) ($_POST['verified'] ?? 0) === 1);
        $notice = 'Email verification updated.';
    }

    if ($action === 'set_sso_link') {
        $r = UserService::setSsoLink(
            $actorId,
            (int) ($_POST['user_id'] ?? 0),
            (string) ($_POST['sso_link'] ?? '')
        );
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'set_password') {
        $r = UserService::setPassword($actorId, (int) ($_POST['user_id'] ?? 0), (string) ($_POST['password'] ?? ''));
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'set_guac') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId > 0) {
            // Blank password / TOTP means keep whatever is already stored.
            $pw   = (string) ($_POST['guac_password'] ?? '');
            $totp = trim((string) ($_POST['guac_totp_secret'] ?? ''));
            // The server fetches and proxies the lab address, so it must be a web
            // address; non-administrators may only pick a registered lab node.
            $guacUrl = trim((string) ($_POST['guac_base_url'] ?? ''));
            if ($guacUrl !== '' && (preg_match('#^https?://[^\s/]+#i', $guacUrl) !== 1
                || (!Acl::isAdmin($actorId) && !GuacamoleService::baseUrlAllowed($guacUrl)))) {
                AuditLog::record('guac_account_refused', $actorId, 'user', $targetId);
                http_response_code(400);
                exit('That lab address is not allowed. Use the address of a registered lab node.');
            }
            GuacamoleService::saveAccount(
                $targetId,
                (string) ($_POST['guac_base_url'] ?? ''),
                (string) ($_POST['guac_username'] ?? ''),
                $pw === '' ? null : $pw,
                $totp === '' ? null : $totp
            );
            $notice = 'Lab access updated.';
        }
    }

    if ($action === 'clear_guac') {
        GuacamoleService::clearAccount((int) ($_POST['user_id'] ?? 0));
        $notice = 'Lab access removed.';
    }

    if ($action === 'reset_certificate') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        if ($targetId > 0 && $courseId > 0) {
            $notice = CertificateService::revoke($targetId, $courseId, $actorId)
                ? 'Certificate reset for this course.'
                : 'No certificate was recorded for this course.';
        }
    }

    if ($action === 'email_certificate') {
        $targetId   = (int) ($_POST['user_id'] ?? 0);
        $courseId   = (int) ($_POST['course_id'] ?? 0);
        $course     = CourseService::getById($courseId);
        $completion = CertificateService::getCompletion($targetId, $courseId);
        if ($course === null || $completion === null || !CertificateService::available($targetId, $course)) {
            $error = 'That learner has no valid certificate for this course to send.';
        } elseif (NotificationService::emailCertificate($targetId, $course, $completion)) {
            AuditLog::record('certificate_emailed', $actorId, 'course', $courseId, 'user=' . $targetId);
            $notice = 'Certificate emailed to the learner.';
        } else {
            $error = 'The certificate was not sent: email is turned off or the learner has no email address.';
        }
    }

    if ($action === 'set_drip_start' || $action === 'clear_drip_start') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        // A personal drip start beats the cohort schedule; clearing it reverts.
        $when = $action === 'clear_drip_start' ? null : dbDateTime((string) ($_POST['drip_start_at'] ?? ''));
        if ($targetId > 0 && $courseId > 0 && ($when !== null || $action === 'clear_drip_start')) {
            $ok = EnrollmentService::setDripStart($targetId, $courseId, $when, $actorId);
            $notice = $ok
                ? ($when === null ? 'Personal schedule cleared for that course.' : 'Personal schedule saved.')
                : 'Could not update the schedule (no active enrollment).';
        } else {
            $error = 'Enter a valid date for the personal schedule.';
        }
    }

    if ($action === 'set_enroll_date' || $action === 'reset_enroll_date') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        // Reset uses null (now); Save uses the posted datetime.
        $when = $action === 'reset_enroll_date' ? null : (string) ($_POST['enrolled_at'] ?? '');
        if ($targetId > 0 && $courseId > 0) {
            $ok = EnrollmentService::setEnrolledAt($targetId, $courseId, $when, $actorId);
            $notice = $ok
                ? ($action === 'reset_enroll_date' ? 'Enrollment date reset to now.' : 'Enrollment date updated.')
                : 'Could not update the enrollment date (no active enrollment or invalid date).';
        }
    }

    // Force completion fabricates grades: administrators only.
    if ($action === 'force_complete') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $day      = (string) ($_POST['completed_on'] ?? '');
        // Noon in the display zone, so the date reads the same in every US zone.
        $when     = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? dbDateTime($day . ' 12:00') : null;
        if (!Acl::isAdmin($actorId)) {
            $error = 'Only an administrator can force a course complete.';
        } elseif ($when === null || Database::epoch($when) > time()) {
            $error = 'Enter a completion date that is not in the future.';
        } elseif ($targetId > 0 && $courseId > 0) {
            $r = ForceCompletionService::complete($targetId, $courseId, $when, $actorId);
            if ($r['status'] === 'ok') {
                $notice = $r['message'];
            } else {
                $error = $r['message'];
            }
        }
    }

    // ---------------------------------------------------- two-factor (admin)
    // Turning it off destroys the stored secret; the learner enrolls again.
    if ($action === 'admin_disable_totp') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $target   = UserService::getById($targetId);
        if ($target === null) {
            $error = 'User not found.';
        } elseif ((int) ($target['totp_enabled'] ?? 0) !== 1) {
            $error = 'That account does not have two-factor authentication turned on.';
        } else {
            Auth::disableTotp($targetId);
            AuditLog::record('totp_admin_disabled', $actorId, 'user', $targetId, (string) $target['username']);
            NotificationService::twoFactorDisabled($target, true);
            $notice = 'Two-factor authentication turned off for ' . $target['username']
                    . '. They can set it up again from their profile.';
        }
    }

    // Show the existing secret only in answer to this POST, never on a page load.
    if ($action === 'reveal_totp') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $target   = UserService::getById($targetId);
        $secret   = $target !== null && $target['totp_secret_encrypted'] !== null
            ? Encryption::decrypt((string) $target['totp_secret_encrypted'])
            : null;
        if ($target === null || $secret === null || $secret === '') {
            $error = 'There is no two-factor secret stored for that account.';
        } else {
            $revealTotp = [
                'user_id' => $targetId,
                'secret'  => $secret,
                'qr'      => Qr::svg(Totp::provisioningUri($secret, (string) $target['username'])),
            ];
            AuditLog::record('totp_secret_revealed', $actorId, 'user', $targetId, (string) $target['username']);
        }
    }

    if ($action === 'delete_user') {
        // Destructive: check the typed confirmation word server-side too.
        if (!Security::confirmedByPhrase()) {
            $error = 'The account was not deleted: type ' . Security::CONFIRM_PHRASE . ' in the confirmation box to delete an account.';
            $r = ['status' => 'blocked', 'message' => $error];
        } else {
            $r = UserService::delete($actorId, (int) ($_POST['user_id'] ?? 0));
        }
        if ($r['status'] === 'ok') {
            // Fall through to the list view after a successful delete.
            $_GET['edit'] = 0;
            $notice = $r['message'];
        } else {
            $error = $r['message'];
        }
    }
}

$groups   = Database::run('SELECT id, name, label FROM acl_groups ORDER BY name')->fetchAll();
$courses  = CourseService::listAll();
$editId   = (int) ($_GET['edit'] ?? 0);
$editing  = $editId > 0 ? UserService::getById($editId) : null;
$userCourseIds = $editing !== null ? EnrollmentService::directCourseIds($editId) : [];

// Courses with a recorded completion (any course, not only current
// enrollments), so an admin can reset the certificate.
$certCourses = [];
if ($editing !== null) {
    foreach ($courses as $c) {
        if (CertificateService::getCompletion($editId, (int) $c['id']) !== null) {
            $certCourses[] = [
                'course'    => $c,
                'available' => CertificateService::available($editId, $c),
                'progress'  => LessonService::courseProgress($editId, (int) $c['id']),
            ];
        }
    }
}

// Direct enrollments; the enrollment date starts the drip clock.
$userEnrollments = $editing !== null ? EnrollmentService::userEnrollments($editId) : [];
// Which of this learner's courses currently have drip release disabled.
$dripExemptMap   = $editing !== null ? EnrollmentService::dripExemptMap($editId) : [];
// A personal drip start, where one has been set instead of the cohort's.
$dripStartMap    = $editing !== null ? EnrollmentService::dripStartMap($editId) : [];

$pageTitle   = 'Users';
$currentPage = 'users';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php if ($editing !== null): ?>
    <?php $userRoleIds = UserService::roleIds($editId); ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-person-gear"></i> Edit <?= e($editing['username']) ?></h3>
        <p class="muted">
            <?= e($editing['email']) ?> &middot; <?= e($editing['auth_source']) ?>
            <?php if (!empty($editing['sso_link'])): ?>
                &middot; single sign-on allowed (<?= e($editing['sso_link']) ?>)
            <?php endif; ?>
        </p>

        <?php if (\Lms\Impersonation::canImpersonate($actorId, $editId)): ?>
            <form method="post" action="/impersonate.php" style="margin-bottom:16px;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="start">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <button class="btn btn-secondary" type="submit">
                    <i class="bi bi-incognito"></i> Impersonate this user
                </button>
                <span class="muted" style="margin-left:8px;">Browse the site as <?= e($editing['username']) ?>; return anytime from the banner.</span>
            </form>
        <?php endif; ?>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_name">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="card-grid">
                <div class="form-group"><label for="edit_first_name">First name</label>
                    <input class="form-control" type="text" id="edit_first_name" name="first_name"
                           value="<?= e($editing['first_name'] ?? '') ?>" required></div>
                <div class="form-group"><label for="edit_last_name">Last name</label>
                    <input class="form-control" type="text" id="edit_last_name" name="last_name"
                           value="<?= e($editing['last_name'] ?? '') ?>" required></div>
            </div>
            <button class="btn" type="submit">Save name</button>
        </form>

        <div class="alert alert-warning" style="margin-bottom:12px;">
            <i class="bi bi-exclamation-triangle"></i>
            Assigning a login or personal email that matches a real person's Microsoft 365 address can let this
            account reach that person's Teams channels and mailbox through the platform. The login email must be
            unique; personal emails may be duplicated deliberately, so set them with care.
        </div>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_email">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="form-group"><label for="edit_email">Login email <span class="muted">(used to sign in; must be unique)</span></label>
                <input class="form-control" type="email" id="edit_email" name="email"
                       value="<?= e($editing['email'] ?? '') ?>" required></div>
            <button class="btn" type="submit">Save login email</button>
        </form>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_personal_email">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="form-group"><label for="edit_personal_email">Personal email <span class="muted">(communications only; leave blank to remove)</span></label>
                <input class="form-control" type="email" id="edit_personal_email" name="personal_email"
                       value="<?= e($editing['personal_email'] ?? '') ?>"></div>
            <button class="btn" type="submit">Save personal email</button>
        </form>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_roles">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="form-group">
                <label>Roles</label>
                <?php foreach ($groups as $g): ?>
                    <label style="display:block; font-weight:normal;">
                        <input type="checkbox" name="roles[]" value="<?= e((string) $g['id']) ?>"
                            <?= in_array((int) $g['id'], $userRoleIds, true) ? 'checked' : '' ?>>
                        <?= e($g['label']) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <button class="btn" type="submit">Save roles</button>
        </form>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_active">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <input type="hidden" name="active" value="<?= (int) $editing['is_active'] === 1 ? '0' : '1' ?>">
            <button class="btn btn-secondary" type="submit">
                <?= (int) $editing['is_active'] === 1 ? 'Deactivate' : 'Activate' ?> account
            </button>
        </form>

        <?php $rememberedDevices = \Lms\RememberDevice::countFor($editId); ?>
        <?php if ($rememberedDevices > 0): ?>
            <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="forget_devices">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <p class="muted" style="margin-bottom:6px;">
                    Kept signed in on <?= e((string) $rememberedDevices) ?> device<?= $rememberedDevices === 1 ? '' : 's' ?>.
                </p>
                <button class="btn btn-secondary" type="submit">Forget remembered devices</button>
            </form>
        <?php endif; ?>

        <?php $isVerified = (int) ($editing['email_verified'] ?? 0) === 1; ?>
        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_email_verified">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <input type="hidden" name="verified" value="<?= $isVerified ? '0' : '1' ?>">
            <p class="muted" style="margin-bottom:6px;">
                Email <?= $isVerified ? 'is verified.' : 'is not verified, so this account cannot sign in until it is.' ?>
            </p>
            <?php if (!($isVerified && $editId === $actorId)): ?>
                <button class="btn btn-secondary" type="submit">
                    <?= $isVerified ? 'Mark email unverified' : 'Mark email verified' ?>
                </button>
            <?php endif; ?>
        </form>

        <?php
        // Sign-in method: lets an administrator allow SSO on a local account.
        // Only configured providers are offered.
        $ssoProviders = [];
        if (OidcService::isEnabled()) {
            // Keep just the provider's name from the button label.
            $ssoProviders['oidc'] = preg_replace('/^sign in with\s+/i', '', OidcService::buttonLabel());
        }
        if (SamlService::isEnabled()) {
            $ssoProviders['saml'] = 'SAML identity provider';
        }
        $currentLink = (string) ($editing['sso_link'] ?? '');
        ?>
        <?php if (($editing['auth_source'] ?? 'local') === 'local'): ?>
            <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-bottom:16px;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="set_sso_link">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <div class="form-group">
                    <label for="edit_sso_link">Sign-in method</label>
                    <?php if ($ssoProviders === []): ?>
                        <p class="muted">No single sign-on provider is configured, so this account signs in with its password.
                            Set one up under Integrations &gt; SAML Single Sign-On to offer single sign-on.</p>
                    <?php else: ?>
                        <select class="form-control" id="edit_sso_link" name="sso_link">
                            <option value="" <?= $currentLink === '' ? 'selected' : '' ?>>Password only</option>
                            <?php foreach ($ssoProviders as $key => $label): ?>
                                <option value="<?= e($key) ?>" <?= $currentLink === $key ? 'selected' : '' ?>>
                                    Password or single sign-on (<?= e($label) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="muted" style="margin-top:6px;">
                            Single sign-on will not claim a password account by itself, because that would step around the
                            account's password and second factor. Allowing it here lets <?= e($editing['username']) ?> sign in
                            either way, matched on <?= e($editing['email'] ?? '') ?>. Only do this when you are satisfied the
                            same person owns that directory account.
                            <?php if ($currentLink !== '' && !empty($editing['sso_subject'])): ?>
                                <br>Currently bound to a directory identity; switching the method here releases that binding.
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </div>
                <?php if ($ssoProviders !== []): ?>
                    <button class="btn" type="submit">Save sign-in method</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>

        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_password">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="form-group">
                <label for="password">Reset password</label>
                <input class="form-control" type="password" id="password" name="password" required>
            </div>
            <button class="btn btn-secondary" type="submit">Set password</button>
        </form>

        <?php $totpOn = (int) ($editing['totp_enabled'] ?? 0) === 1; ?>
        <hr style="margin:16px 0; border:0; border-top:1px solid var(--border);">
        <h4 style="margin:0 0 8px;"><i class="bi bi-shield-lock"></i> Two-factor authentication</h4>
        <?php if (!$totpOn): ?>
            <p class="muted" style="margin:0 0 10px;">Not set up on this account. Only the account holder can
                enroll it, from their own profile.</p>
        <?php else: ?>
            <p class="muted" style="margin:0 0 10px;">Enabled. Turn it off when someone has lost the
                authenticator and cannot produce a code; the stored secret is destroyed and they enroll again
                from their profile.</p>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                      data-confirm="Show the two-factor secret for &quot;<?= e($editing['username']) ?>&quot;? Anyone who reads it can generate this account's codes, and the view is recorded in the audit log."
                      data-confirm-title="Show two-factor secret" data-confirm-button="Show secret">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reveal_totp">
                    <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                    <button class="btn btn-secondary" type="submit"><i class="bi bi-qr-code"></i> Show secret and QR code</button>
                </form>
                <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                      data-confirm="Turn off two-factor authentication for &quot;<?= e($editing['username']) ?>&quot;? The stored secret is destroyed and they will have to set it up again."
                      data-confirm-title="Turn off two-factor" data-confirm-button="Turn it off" data-confirm-danger>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="admin_disable_totp">
                    <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                    <button class="btn btn-danger" type="submit"><i class="bi bi-shield-slash"></i> Turn off two-factor</button>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($revealTotp !== null && (int) $revealTotp['user_id'] === $editId): ?>
            <div class="alert alert-warning" style="margin-top:12px;">
                <p style="margin:0 0 8px;"><strong>This is the whole second factor.</strong> Scanning it puts this
                    account's codes on another device, which is worth doing only on the account holder's own phone,
                    with them present. Leave the page to clear it; it is not shown again without asking.</p>
                <div style="margin:12px 0;"><?= $revealTotp['qr'] /* trusted server-generated SVG */ ?></div>
                <p style="margin:0;">Or enter this key by hand:<br>
                    <code style="font-size:1.05rem; letter-spacing:0.08em;"><?= e($revealTotp['secret']) ?></code></p>
            </div>
        <?php endif; ?>

        <?php if ($editId !== $actorId): ?>
            <hr style="margin:16px 0; border:0; border-top:1px solid var(--border);">
            <form method="post" action="/admin/users.php"
                  data-confirm="Permanently delete the account &quot;<?= e($editing['username']) ?>&quot;? This cannot be undone."
                  data-confirm-title="Delete user" data-confirm-button="Delete user" data-confirm-danger
                  data-confirm-phrase="<?= e(Security::CONFIRM_PHRASE) ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <button class="btn btn-danger" type="submit"><i class="bi bi-trash"></i> Delete user</button>
                <span class="muted" style="margin-left:8px;">Removes the account; created courses and media are kept but unassigned.</span>
            </form>
        <?php endif; ?>
    </div>

    <?php $guac = GuacamoleService::accountFor($editId); ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-pc-display"></i> Guacamole lab access</h3>
        <p class="muted">The learner's personal lab server and login, used by lessons whose sign-on method is
            <em>User profile</em>. The password and TOTP secret are stored encrypted.</p>
        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_guac">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <div class="card-grid">
                <div class="form-group"><label for="guac_base_url">Lab server URL</label>
                    <input class="form-control" type="url" id="guac_base_url" name="guac_base_url"
                           placeholder="https://labs.example.com" value="<?= e((string) ($guac['base_url'] ?? '')) ?>"></div>
                <div class="form-group"><label for="guac_username">Lab username</label>
                    <input class="form-control" type="text" id="guac_username" name="guac_username" autocomplete="off"
                           value="<?= e((string) ($guac['username'] ?? '')) ?>"></div>
                <div class="form-group"><label for="guac_password">Lab password</label>
                    <input class="form-control" type="password" id="guac_password" name="guac_password" autocomplete="new-password"
                           placeholder="<?= !empty($guac['password_enc']) ? 'Stored — leave blank to keep' : '' ?>"></div>
                <div class="form-group"><label for="guac_totp_secret">TOTP secret (optional)</label>
                    <input class="form-control" type="password" id="guac_totp_secret" name="guac_totp_secret" autocomplete="off"
                           placeholder="<?= !empty($guac['totp_secret_enc']) ? 'Stored — leave blank to keep' : '' ?>"></div>
            </div>
            <button class="btn" type="submit">Save lab access</button>
        </form>
        <?php if ($guac !== null): ?>
            <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin-top:8px;"
                  data-confirm="Remove this learner's Guacamole lab access?" data-confirm-title="Remove lab access"
                  data-confirm-button="Remove" data-confirm-danger>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="clear_guac">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <button class="btn btn-secondary" type="submit"><i class="bi bi-trash"></i> Remove lab access</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-journal-text"></i> Course access</h3>
        <p class="muted">Direct per-user enrollments. Access granted through a student group is managed under Student Groups.</p>
        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_courses">
            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
            <?php if ($courses === []): ?>
                <p class="muted">No courses exist yet.</p>
            <?php else: ?>
                <div class="form-group" style="max-height:320px; overflow-y:auto;">
                    <?php foreach ($courses as $c): ?>
                        <?php
                        $enrolled = in_array((int) $c['id'], $userCourseIds, true);
                        // Progress and certificate status only matter once enrolled.
                        $prog = $enrolled ? LessonService::courseProgress($editId, (int) $c['id']) : null;
                        $hasCert = $enrolled && CertificateService::available($editId, $c);
                        $done = $prog !== null && $prog['total'] > 0 && $prog['percent'] >= 100;
                        ?>
                        <label style="display:flex; align-items:center; gap:8px; font-weight:normal; padding:4px 0;">
                            <input type="checkbox" name="courses[]" value="<?= e((string) $c['id']) ?>"
                                <?= $enrolled ? 'checked' : '' ?>>
                            <span><?= e($c['title']) ?> <span class="muted">(<?= e($c['status']) ?>)</span></span>
                            <?php
                            // Drip exemption toggle, shown only for an enrolled course.
                            $exempt = !empty($dripExemptMap[(int) $c['id']]);
                            ?>
                            <label class="drip-toggle muted" title="When on, this learner sees every chapter immediately, ignoring the drip schedule"
                                   style="display:<?= $enrolled ? 'inline-flex' : 'none' ?>; align-items:center; gap:4px; font-size:0.8rem; margin-left:auto;">
                                <input type="checkbox" name="no_drip[]" value="<?= e((string) $c['id']) ?>" <?= $exempt ? 'checked' : '' ?>>
                                <i class="bi bi-hourglass-bottom"></i> disable drip
                            </label>
                            <?php if ($enrolled && $prog !== null): ?>
                                <?php if ($prog['total'] === 0): ?>
                                    <span class="muted" style="font-size:0.8rem;">no lessons</span>
                                <?php else: ?>
                                    <span class="muted" style="font-size:0.8rem;">
                                        <i class="bi <?= $done ? 'bi-check-circle-fill' : 'bi-hourglass-split' ?>"
                                           style="color:<?= $done ? 'var(--success)' : 'var(--muted)' ?>;"></i>
                                        <?= e((string) $prog['completed']) ?>/<?= e((string) $prog['total']) ?>
                                        (<?= e((string) $prog['percent']) ?>%)
                                    </span>
                                <?php endif; ?>
                                <?php if ($hasCert): ?>
                                    <span class="muted" style="font-size:0.8rem;" title="This learner has earned a certificate for this course">
                                        <i class="bi bi-award" style="color:var(--success);"></i> Certificate earned
                                    </span>
                                <?php elseif ($done && (int) ($c['issues_certificate'] ?? 1) !== 1): ?>
                                    <span class="muted" style="font-size:0.8rem;">no certificate</span>
                                <?php elseif ($done): ?>
                                    <span class="muted" style="font-size:0.8rem;" title="Completed, but a graded assessment has not been passed">
                                        <i class="bi bi-exclamation-circle"></i> cert pending
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <button class="btn" type="submit">Save course access</button>
            <?php endif; ?>
        </form>
        <script nonce="<?= e(cspNonce()) ?>">
            // The "disable drip" toggle shows only for courses with enroll checked.
            (function () {
                document.querySelectorAll('input[name="courses[]"]').forEach(function (cb) {
                    var row = cb.closest('label');
                    var drip = row && row.querySelector('.drip-toggle');
                    if (!drip) { return; }
                    cb.addEventListener('change', function () {
                        drip.style.display = cb.checked ? 'inline-flex' : 'none';
                        if (!cb.checked) {
                            var d = drip.querySelector('input');
                            if (d) { d.checked = false; }
                        }
                    });
                });
            })();
        </script>

        <?php if ($certCourses !== []): ?>
            <hr style="margin:16px 0; border:0; border-top:1px solid var(--border);">
            <h4 style="margin:0 0 6px;"><i class="bi bi-award"></i> Certificates</h4>
            <p class="muted" style="margin-top:0;">Reset clears the recorded completion. If the learner is still 100% complete, the certificate re-issues with a new serial when they next open the course.</p>
            <?php foreach ($certCourses as $cc): ?>
                <?php $prog = $cc['progress']; ?>
                <div style="display:flex; align-items:center; gap:10px; padding:6px 0; border-bottom:1px solid #eee; flex-wrap:wrap;">
                    <span style="flex:1; min-width:160px;"><?= e($cc['course']['title']) ?></span>
                    <?php if ($cc['available']): ?>
                        <span class="muted" style="font-size:0.8rem;"><i class="bi bi-award" style="color:var(--success);"></i> Certificate earned</span>
                    <?php else: ?>
                        <span class="muted" style="font-size:0.8rem;" title="A completion is recorded but the course is no longer fully complete">
                            <i class="bi bi-exclamation-triangle" style="color:#8a5a00;"></i> Recorded, but course is <?= e((string) $prog['percent']) ?>% complete
                        </span>
                    <?php endif; ?>
                    <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                          data-confirm="Reset this learner's certificate for &quot;<?= e($cc['course']['title']) ?>&quot;?"
                          data-confirm-title="Reset certificate" data-confirm-button="Reset" data-confirm-danger>
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="reset_certificate">
                        <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $cc['course']['id']) ?>">
                        <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
                    </form>
                    <?php if ($cc['available']): ?>
                        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                              data-confirm="Email this learner their certificate for &quot;<?= e($cc['course']['title']) ?>&quot;?"
                              data-confirm-title="Email certificate" data-confirm-button="Send">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="email_certificate">
                            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                            <input type="hidden" name="course_id" value="<?= e((string) $cc['course']['id']) ?>">
                            <button class="btn btn-secondary" type="submit"><i class="bi bi-envelope"></i> Email certificate</button>
                        </form>
                        <?php if (Acl::isAdmin($actorId)): ?>
                            <a class="btn btn-secondary" title="Download this learner's certificate as a PDF"
                               href="/admin/users.php?export=certificate&amp;user_id=<?= e((string) $editId) ?>&amp;course_id=<?= e((string) $cc['course']['id']) ?>">
                                <i class="bi bi-download"></i> Download
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($userEnrollments !== []): ?>
            <hr style="margin:16px 0; border:0; border-top:1px solid var(--border);">
            <h4 style="margin:0 0 6px;"><i class="bi bi-calendar-event"></i> Enrollment dates</h4>
            <p class="muted" style="margin-top:0;">The enrollment date starts the drip-release clock for a course. Change it to reschedule timed content, or reset it to now to restart the schedule for this learner.
                If the learner is in a student group with a class start date, that cohort schedule wins, unless you set a personal schedule below.</p>
            <?php foreach ($userEnrollments as $en): ?>
                <?php $edt = Database::epoch((string) $en['enrolled_at']); ?>
                <div style="display:flex; gap:8px; align-items:center; padding:6px 0; border-bottom:1px solid #eee; flex-wrap:wrap;">
                    <span style="flex:1; min-width:160px;"><?= e($en['title']) ?></span>
                    <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                          style="display:flex; gap:6px; align-items:center; margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_enroll_date">
                        <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $en['course_id']) ?>">
                        <input class="form-control" type="datetime-local" name="enrolled_at" style="max-width:220px;"
                               value="<?= e($edt !== null ? date('Y-m-d\TH:i', $edt) : '') ?>">
                        <button class="btn btn-secondary" type="submit" title="Save this enrollment date"><i class="bi bi-save"></i> Save</button>
                    </form>
                    <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="reset_enroll_date">
                        <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $en['course_id']) ?>">
                        <button class="btn btn-secondary" type="submit" title="Reset the enrollment date to now"><i class="bi bi-arrow-counterclockwise"></i> Reset to now</button>
                    </form>
                </div>
                <?php
                // Personal schedule for this course; blank follows the group.
                $personal = $dripStartMap[(int) $en['course_id']] ?? null;
                $pdt      = $personal !== null ? Database::epoch($personal) : null;
                ?>
                <div style="display:flex; gap:8px; align-items:center; padding:0 0 10px 16px; border-bottom:1px solid #eee; flex-wrap:wrap;">
                    <span class="muted" style="flex:1; min-width:160px; font-size:0.85rem;">
                        <i class="bi bi-person-gear"></i> Personal schedule
                        <?= $personal === null ? '(following their group or enrollment date)' : '' ?>
                    </span>
                    <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                          style="display:flex; gap:6px; align-items:center; margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_drip_start">
                        <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $en['course_id']) ?>">
                        <input class="form-control" type="date" name="drip_start_at" style="max-width:180px;"
                               value="<?= e($pdt !== null ? date('Y-m-d', $pdt) : '') ?>">
                        <button class="btn btn-secondary" type="submit" title="Use this start date for this learner only"><i class="bi bi-save"></i> Save</button>
                    </form>
                    <?php if ($personal !== null): ?>
                        <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin:0;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="clear_drip_start">
                            <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                            <input type="hidden" name="course_id" value="<?= e((string) $en['course_id']) ?>">
                            <button class="btn btn-secondary" type="submit" title="Follow the cohort again">Clear</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if (Acl::isAdmin($actorId)): ?>
            <?php require __DIR__ . '/../includes/partials/admin/users-force-completion.php'; ?>
        <?php endif; ?>

        <p style="margin-top:12px;"><a href="/admin/users.php">Back to all users</a></p>
    </div>
<?php else: ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-person-plus"></i> New user</h3>
        <form method="post" action="/admin/users.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_user">
            <div class="form-group"><label for="username">Username</label>
                <input class="form-control" type="text" id="username" name="username" required
                       style="max-width:200px;"></div>
            <div class="form-group"><label for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email" required></div>
            <div class="card-grid">
                <div class="form-group"><label for="first_name">First name</label>
                    <input class="form-control" type="text" id="first_name" name="first_name" required></div>
                <div class="form-group"><label for="last_name">Last name</label>
                    <input class="form-control" type="text" id="last_name" name="last_name" required></div>
            </div>
            <div class="form-group"><label for="npassword">Password</label>
                <input class="form-control" type="password" id="npassword" name="password" required></div>
            <div class="form-group">
                <label>Roles</label>
                <?php foreach ($groups as $g): ?>
                    <label style="display:block; font-weight:normal;">
                        <input type="checkbox" name="roles[]" value="<?= e((string) $g['id']) ?>"
                            <?= $g['name'] === 'student' ? 'checked' : '' ?>>
                        <?= e($g['label']) ?>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php if ($courses !== []): ?>
                <div class="form-group">
                    <label>Course access (optional)</label>
                    <div style="max-height:200px; overflow-y:auto;">
                        <?php foreach ($courses as $c): ?>
                            <label style="display:block; font-weight:normal;">
                                <input type="checkbox" name="courses[]" value="<?= e((string) $c['id']) ?>">
                                <?= e($c['title']) ?> <span class="muted">(<?= e($c['status']) ?>)</span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
            <div class="form-group">
                <label style="font-weight:normal;"><input type="checkbox" name="is_active" value="1" checked> Active</label>
            </div>
            <button class="btn" type="submit">Create user</button>
        </form>
    </div>

    <div class="card">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
            <h3 style="margin:0;"><i class="bi bi-people"></i> All users</h3>
            <a class="btn btn-secondary" href="/admin/users.php?export=csv">
                <i class="bi bi-download"></i> Export CSV
            </a>
        </div>
        <div style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-top:12px;">
            <div class="form-group" style="flex:1; min-width:240px; max-width:360px; margin:0;">
                <input class="form-control" type="search" id="user-search"
                       placeholder="Search by first or last name, username, email, or personal email"
                       autocomplete="off"
                       aria-label="Search users by first or last name, username, email, or personal email">
            </div>
            <div class="form-group" style="min-width:200px; margin:0;">
                <label for="user-role-filter" style="font-size:0.85rem;">Role</label>
                <select class="form-control" id="user-role-filter" aria-label="Filter users by role">
                    <option value="">All roles</option>
                    <?php foreach ($groups as $g): ?>
                        <option value="<?= e(strtolower((string) $g['name'])) ?>">
                            <?= e($g['label'] !== '' ? $g['label'] : $g['name']) ?>
                        </option>
                    <?php endforeach; ?>
                    <option value="__none__">No role</option>
                </select>
            </div>
        </div>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;" id="user-table">
            <thead><tr>
                <th>Username</th>
                <th>Email</th>
                <th class="sortable" data-sort-key="roles" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Roles<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="active" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Active<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="enrolled" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Enrolled<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="lastlogin" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Last login<span class="sort-ind" aria-hidden="true"></span></th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach (UserService::listAll() as $u): ?>
                <?php
                // Search text: SSO accounts carry only full_name, others only the parts.
                $hay = strtolower(preg_replace('/\s+/', ' ', trim(
                    ($u['full_name'] ?? '') . ' ' . ($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')
                    . ' ' . $u['username'] . ' ' . $u['email'] . ' ' . ($u['personal_email'] ?? '')
                )));
                // Sort keys: 1/0 for active, unix seconds for dates (0 = never).
                $enrolledTs = \Lms\Database::epoch((string) ($u['created_at'] ?? '')) ?? 0;
                $lastLoginTs = \Lms\Database::epoch((string) ($u['last_login_at'] ?? '')) ?? 0;
                ?>
                <?php
                // Pipe-delimited role names for exact-token filtering; empty = no role.
                $roleNames = array_filter(array_map('trim', explode(',', (string) ($u['roles'] ?? ''))));
                $roleTokens = $roleNames === [] ? '' : '|' . strtolower(implode('|', $roleNames)) . '|';
                ?>
                <tr data-search="<?= e($hay) ?>"
                    data-roles="<?= e(strtolower($u['roles'] ?? '')) ?>"
                    data-role-names="<?= e($roleTokens) ?>"
                    data-active="<?= (int) $u['is_active'] === 1 ? '1' : '0' ?>"
                    data-enrolled="<?= e((string) $enrolledTs) ?>"
                    data-lastlogin="<?= e((string) $lastLoginTs) ?>">
                    <td>
                        <a href="/admin/users.php?edit=<?= e((string) $u['id']) ?>"><?= e($u['username']) ?></a>
                        <?php if (($u['full_name'] ?? '') !== ''): ?>
                            <div class="muted" style="font-size:0.8rem;"><?= e($u['full_name']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="muted">
                        <?= e($u['email']) ?>
                        <?php if (($u['personal_email'] ?? '') !== ''): ?>
                            <div class="muted" style="font-size:0.8rem;" title="Personal (communications) email">
                                <i class="bi bi-envelope"></i> <?= e($u['personal_email']) ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td><?= e($u['roles']) ?></td>
                    <td><?= (int) $u['is_active'] === 1 ? 'Yes' : 'No' ?></td>
                    <td class="muted" style="white-space:nowrap;"><?= e(fmtDateTime($u['created_at'] ?? null, 'M j, Y')) ?></td>
                    <td class="muted" style="white-space:nowrap;">
                        <?php $ll = fmtDateTime($u['last_login_at'] ?? null, 'M j, Y'); ?>
                        <?= $ll !== '' ? e($ll) : '<span class="muted">Never</span>' ?>
                    </td>
                    <td style="text-align:right; white-space:nowrap;">
                        <a href="/admin/users.php?edit=<?= e((string) $u['id']) ?>">Edit</a>
                        <?php if ((int) $u['id'] !== $actorId): ?>
                            <form method="post" action="/admin/users.php" style="display:inline; margin-left:8px;"
                                  data-confirm="Permanently delete the account &quot;<?= e($u['username']) ?>&quot;? This cannot be undone."
                                  data-confirm-title="Delete user" data-confirm-button="Delete user" data-confirm-danger
                                  data-confirm-phrase="<?= e(Security::CONFIRM_PHRASE) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_user">
                                <input type="hidden" name="user_id" value="<?= e((string) $u['id']) ?>">
                                <button type="submit" title="Delete user"
                                        style="background:none; border:0; color:#b02a1f; cursor:pointer; padding:0;">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="muted" id="user-search-empty" style="display:none;">No users match your search and role filter.</p>
        <div id="user-pager" style="display:none; align-items:center; gap:12px; margin-top:12px; flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary" id="user-prev"><i class="bi bi-chevron-left"></i> Previous</button>
            <span class="muted" id="user-page-info"></span>
            <button type="button" class="btn btn-secondary" id="user-next">Next <i class="bi bi-chevron-right"></i></button>
        </div>
    </div>

    <script nonce="<?= e(cspNonce()) ?>">
    (function () {
        var input = document.getElementById('user-search');
        var roleFilter = document.getElementById('user-role-filter');
        var table = document.getElementById('user-table');
        if (!table) { return; }
        var tbody = table.querySelector('tbody');
        var allRows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        var empty = document.getElementById('user-search-empty');
        var pager = document.getElementById('user-pager');
        var pageInfo = document.getElementById('user-page-info');
        var prevBtn = document.getElementById('user-prev');
        var nextBtn = document.getElementById('user-next');

        var PAGE_SIZE = 200;
        var page = 0;
        var sortKey = null;
        var sortDir = 1; // 1 = ascending, -1 = descending

        function compare(a, b) {
            if (sortKey === 'roles') {
                return (a.getAttribute('data-roles') || '')
                    .localeCompare(b.getAttribute('data-roles') || '') * sortDir;
            }
            var av = parseInt(a.getAttribute('data-' + sortKey) || '0', 10);
            var bv = parseInt(b.getAttribute('data-' + sortKey) || '0', 10);
            return (av - bv) * sortDir;
        }

        function render() {
            var q = input ? input.value.trim().toLowerCase() : '';
            var role = roleFilter ? roleFilter.value : '';
            var filtered = [];
            var hidden = [];
            allRows.forEach(function (tr) {
                var matchQ = q === '' || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
                var names = tr.getAttribute('data-role-names') || '';
                var matchRole = role === ''
                    || (role === '__none__' ? names === '' : names.indexOf('|' + role + '|') !== -1);
                (matchQ && matchRole ? filtered : hidden).push(tr);
            });
            if (sortKey) { filtered.sort(compare); }

            var total = filtered.length;
            var pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
            if (page >= pages) { page = pages - 1; }
            if (page < 0) { page = 0; }
            var start = page * PAGE_SIZE;
            var end = start + PAGE_SIZE;

            // One reflow: the visible page slice first, the rest hidden.
            var frag = document.createDocumentFragment();
            filtered.forEach(function (tr, i) {
                tr.style.display = (i >= start && i < end) ? '' : 'none';
                frag.appendChild(tr);
            });
            hidden.forEach(function (tr) {
                tr.style.display = 'none';
                frag.appendChild(tr);
            });
            tbody.appendChild(frag);

            if (empty) { empty.style.display = total === 0 ? '' : 'none'; }
            if (pageInfo) {
                pageInfo.textContent = total === 0
                    ? ''
                    : 'Showing ' + (start + 1) + '–' + Math.min(end, total) + ' of ' + total;
            }
            if (prevBtn) { prevBtn.disabled = page <= 0; }
            if (nextBtn) { nextBtn.disabled = page >= pages - 1; }
            if (pager) { pager.style.display = total > 0 ? 'flex' : 'none'; }
        }

        function updateIndicators() {
            table.querySelectorAll('th.sortable').forEach(function (th) {
                var active = th.getAttribute('data-sort-key') === sortKey;
                var ind = th.querySelector('.sort-ind');
                if (ind) { ind.textContent = active ? (sortDir === 1 ? ' ▲' : ' ▼') : ''; }
                th.setAttribute('aria-sort', active ? (sortDir === 1 ? 'ascending' : 'descending') : 'none');
            });
        }

        function sortBy(key) {
            if (sortKey === key) { sortDir = -sortDir; }
            else { sortKey = key; sortDir = 1; }
            page = 0;
            updateIndicators();
            render();
        }

        table.querySelectorAll('th.sortable').forEach(function (th) {
            th.addEventListener('click', function () { sortBy(th.getAttribute('data-sort-key')); });
            th.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    sortBy(th.getAttribute('data-sort-key'));
                }
            });
        });

        if (input) {
            input.addEventListener('input', function () { page = 0; render(); });
        }
        if (roleFilter) {
            roleFilter.addEventListener('change', function () { page = 0; render(); });
        }
        if (prevBtn) { prevBtn.addEventListener('click', function () { page--; render(); }); }
        if (nextBtn) { nextBtn.addEventListener('click', function () { page++; render(); }); }

        render();
    })();
    </script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
