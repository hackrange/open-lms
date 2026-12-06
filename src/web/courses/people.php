<?php
/**
 * Course people: student enrollments and (for admins) instructor assignments
 * for one course.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\CourseService;
use Lms\EnrollmentService;
use Lms\GroupService;
use Lms\Impersonation;
use Lms\AccessRequestService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque public id, not the sequential course id.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to manage this course.');
}
$courseId    = (int) $course['id'];
$courseToken = CourseService::publicId($course);
$isAdmin     = Acl::isAdmin($uid);

$error = '';
$notice = '';

$findUser = static function (string $needle): ?array {
    $needle = trim($needle);
    if ($needle === '') {
        return null;
    }
    $row = Database::run(
        'SELECT id, username FROM users WHERE username = ? OR email = ? LIMIT 1',
        [$needle, strtolower($needle)]
    )->fetch();
    return $row ?: null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'enroll_student') {
        $target = $findUser((string) ($_POST['identifier'] ?? ''));
        // An instructor may enroll only members of a student group they are
        // assigned to. Anyone else gets the same answer as an unknown name, so
        // this cannot be used to test whether an account exists.
        if ($target && !$isAdmin && !GroupService::isStudentOf($uid, (int) $target['id'])) {
            $target = null;
        }
        if ($target) {
            EnrollmentService::enroll((int) $target['id'], $courseId, $uid);
            $notice = 'Enrolled ' . $target['username'] . '.';
        } else {
            $error = $isAdmin
                ? 'No user found with that username or email.'
                : 'No student of yours matches that username or email. You can enroll students from the groups you instruct.';
        }
    }

    if ($action === 'drop_student') {
        EnrollmentService::drop((int) ($_POST['user_id'] ?? 0), $courseId, $uid);
        $notice = 'Enrollment removed.';
    }

    // Admin only.
    if ($isAdmin && $action === 'assign_instructor') {
        $target = $findUser((string) ($_POST['identifier'] ?? ''));
        if ($target) {
            EnrollmentService::assignInstructor($courseId, (int) $target['id'], $uid);
            $notice = 'Assigned ' . $target['username'] . ' as an instructor.';
        } else {
            $error = 'No user found with that username or email.';
        }
    }
    if ($isAdmin && $action === 'unassign_instructor') {
        EnrollmentService::unassignInstructor($courseId, (int) ($_POST['user_id'] ?? 0), $uid);
        $notice = 'Instructor removed.';
    }

    if ($action === 'assign_group') {
        $groupId = (int) ($_POST['group_id'] ?? 0);
        // An instructor may attach only a group they are assigned to.
        if ($groupId > 0 && ($isAdmin || GroupService::isInstructor($uid, $groupId))) {
            GroupService::assignToCourse($uid, $courseId, $groupId);
            $notice = 'Group assigned to this course.';
        } elseif ($groupId > 0) {
            $error = 'You can assign only the groups you instruct.';
        }
    }
    if ($action === 'unassign_group') {
        GroupService::unassignFromCourse($uid, $courseId, (int) ($_POST['group_id'] ?? 0));
        $notice = 'Group removed from this course.';
    }

    // Decide an access request (approving enrolls). The service scopes the
    // request id to this course.
    if ($action === 'decide_request') {
        $decision = (string) ($_POST['decision'] ?? '');
        $ok = AccessRequestService::decide(
            (int) ($_POST['request_id'] ?? 0),
            $courseId,
            $decision,
            $uid
        );
        if ($ok) {
            $notice = $decision === 'approved'
                ? 'Access request approved and the student enrolled.'
                : 'Access request declined.';
        } else {
            $error = 'That access request could not be updated.';
        }
    }

    if ($action === 'message_group' && !$isAdmin
        && \Lms\RateLimiter::isLocked('groupmsg:' . $uid)) {
        // Rate limit, so the school address cannot be used for bulk mail.
        $error = 'You have sent several group messages in the last hour. Please wait before sending another.';
        $action = '';
    }
    if ($action === 'message_group') {
        if (!$isAdmin) {
            \Lms\RateLimiter::recordFailure('groupmsg:' . $uid, 6, 3600);
        }
        // Only the groups assigned to this course and the people enrolled in
        // it can be written to, whatever the form posts.
        $msgAllowedGroups = array_map(
            static fn ($g) => (int) $g['id'],
            GroupService::listCourseGroups($courseId)
        );
        $msgAllowedUsers = array_map(
            static fn ($e) => (int) $e['user_id'],
            EnrollmentService::listEnrollments($courseId)
        );
        foreach ($msgAllowedGroups as $g) {
            foreach (GroupService::listMembers($g) as $m) {
                $msgAllowedUsers[] = (int) $m['user_id'];
            }
        }
        $msgAllowedUsers = array_values(array_unique($msgAllowedUsers));
        $msgActorId      = $uid;
        require __DIR__ . '/../includes/partials/message-handle.php';
        $msgResult['status'] === 'ok' ? $notice = $msgResult['message'] : $error = $msgResult['message'];
    }

    // Wording for this course's enrollment and approval emails.
    if ($action === 'save_email_template') {
        $ok = Lms\EmailTemplateService::save(
            $uid,
            $courseId,
            (string) ($_POST['template_key'] ?? ''),
            [
                'subject'      => (string) ($_POST['subject'] ?? ''),
                'heading'      => (string) ($_POST['heading'] ?? ''),
                'body'         => (string) ($_POST['body'] ?? ''),
                'button_label' => (string) ($_POST['button_label'] ?? ''),
            ],
            !empty($_POST['is_enabled'])
        );
        $ok ? $notice = 'Email template saved.' : $error = 'That email template does not exist.';
    }
    if ($action === 'reset_email_template') {
        $ok = Lms\EmailTemplateService::resetToDefault($uid, $courseId, (string) ($_POST['template_key'] ?? ''));
        $ok ? $notice = 'Email template back to the default wording.' : $error = 'That email template does not exist.';
    }
}

// Messaging always uses the active list, so a dropped student can never be
// picked as a recipient, even while the roster shows them.
$showDropped  = ($_GET['show'] ?? '') === 'dropped';
$enrollments  = EnrollmentService::listEnrollments($courseId, $showDropped);
$activeEnrollments = array_values(array_filter(
    $enrollments,
    static fn ($e) => (string) $e['status'] === 'active'
));
$statusCounts = EnrollmentService::statusCounts($courseId);
$droppedCount = (int) ($statusCounts['dropped'] ?? 0);
$instructors  = EnrollmentService::listInstructors($courseId);
$courseGroups = GroupService::listCourseGroups($courseId);
$assignedGroupIds = array_map(static fn ($g) => (int) $g['id'], $courseGroups);
// The picker offers an instructor only the groups they instruct.
$allGroups    = $isAdmin ? GroupService::listGroups() : GroupService::listInstructorGroups($uid);
$accessReqs   = AccessRequestService::listForCourse($courseId);
$pendingReqs  = array_values(array_filter($accessReqs, static fn ($r) => $r['status'] === 'pending'));
$decidedReqs  = array_values(array_filter($accessReqs, static fn ($r) => $r['status'] !== 'pending'));

$pageTitle   = 'People: ' . $course['title'];
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<p class="muted">
    <a href="/courses/edit.php?c=<?= e($courseToken) ?>"><i class="bi bi-arrow-left"></i> Back to course</a>
</p>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
    <div class="alert alert-success"><?= e($notice) ?></div>
<?php endif; ?>

<?php if ($isAdmin): ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-person-workspace"></i> Instructors</h3>
    <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="assign_instructor">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="text" name="identifier" placeholder="Start typing a name, username, or email"
                   data-user-typeahead data-role="instructor" required>
        </div>
        <button class="btn" type="submit">Assign</button>
    </form>
    <ul style="list-style:none; padding:0; margin-top:12px;">
        <?php foreach ($instructors as $ins): ?>
            <li style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #eee;">
                <span><?= e($ins['full_name'] ?: $ins['username']) ?></span>
                <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="unassign_instructor">
                    <input type="hidden" name="user_id" value="<?= e((string) $ins['user_id']) ?>">
                    <button class="btn btn-secondary" type="submit">Remove</button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-people-fill"></i> Student groups</h3>
    <p class="muted">Assign a whole group so every member gets access to this course.</p>
    <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="assign_group">
        <div class="form-group" style="flex:1; margin:0;">
            <select class="form-control" name="group_id" required>
                <option value="">Choose a group</option>
                <?php foreach ($allGroups as $g): ?>
                    <?php if (!in_array((int) $g['id'], $assignedGroupIds, true)): ?>
                        <option value="<?= e((string) $g['id']) ?>"><?= e($g['name']) ?> (<?= e((string) $g['member_count']) ?> members)</option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn" type="submit">Assign group</button>
    </form>
    <ul style="list-style:none; padding:0; margin-top:12px;">
        <?php foreach ($courseGroups as $g): ?>
            <?php
            // Where this cohort's schedule has reached, when it runs on one.
            $groupStart = $g['drip_start_at'] !== null ? (string) $g['drip_start_at'] : null;
            $groupPos   = $groupStart !== null ? Lms\DripService::schedulePosition($courseId, $groupStart) : null;
            ?>
            <li style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #eee;">
                <span><?= e($g['name']) ?> <span class="muted">(<?= e((string) $g['member_count']) ?> members)</span>
                    <br>
                    <span class="muted" style="font-size:0.85rem;">
                        <?php if ($groupPos === null): ?>
                            No class start date; members follow their own enrollment dates.
                        <?php elseif ($groupPos['position'] === 0): ?>
                            Class starts <?= e(fmtDateTime($groupStart, 'M j, Y')) ?>; nothing is open yet.
                        <?php else: ?>
                            Class started <?= e(fmtDateTime($groupStart, 'M j, Y')) ?>, now on
                            <?= e((string) ($groupPos['current']['title'] ?? 'nothing yet')) ?>
                            (<?= e((string) $groupPos['position']) ?> of <?= e((string) $groupPos['total']) ?>).
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <a href="/admin/groups.php?edit=<?= e((string) $g['id']) ?>&tab=courses">Schedule</a>
                        <?php endif; ?>
                    </span>
                </span>
                <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="unassign_group">
                    <input type="hidden" name="group_id" value="<?= e((string) $g['id']) ?>">
                    <button class="btn btn-secondary" type="submit">Remove</button>
                </form>
            </li>
        <?php endforeach; ?>
        <?php if ($courseGroups === []): ?><li class="muted" style="padding:6px 0;">No groups assigned.</li><?php endif; ?>
    </ul>
</div>

<?php if ($courseGroups !== [] || $activeEnrollments !== []): ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-envelope"></i> Message students</h3>
    <p class="muted">Write to a student group by name, to individual students enrolled in this course,
        or to any mix of the two.</p>

    <?php
    // Everyone enrolled, plus group members, who reach the course through
    // the group and so are not in $enrollments.
    $recipientGroups = $courseGroups;
    $recipientPeople = [];
    foreach ($activeEnrollments as $en) {
        $recipientPeople[(int) $en['user_id']] = $en;
    }
    foreach ($courseGroups as $g) {
        foreach (GroupService::listMembers((int) $g['id']) as $m) {
            $recipientPeople[(int) $m['user_id']] ??= $m;
        }
    }
    $recipientPeople = array_values($recipientPeople);
    $recipientPreset = [];

    $composeAction = '/courses/people.php?c=' . $courseToken;
    $composeFields = '<input type="hidden" name="action" value="message_group">';
    require __DIR__ . '/../includes/partials/message-compose.php';
    ?>
</div>
<?php endif; ?>

<?php if ($accessReqs !== [] || AccessRequestService::openFor($course)): ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-envelope-paper"></i> Access requests
        <?php if ($pendingReqs !== []): ?>
            <span class="muted" style="font-size:0.85rem; font-weight:normal;">(<?= e((string) count($pendingReqs)) ?> awaiting review)</span>
        <?php endif; ?>
    </h3>
    <p class="muted">Applications from students who asked to join this invitation-only course.
        Approving one enrolls the student and emails them.</p>

    <?php if ($pendingReqs === []): ?>
        <p class="muted">Nothing is waiting for review.</p>
    <?php endif; ?>

    <?php foreach ($pendingReqs as $req): ?>
        <details style="border-bottom:1px solid #eee; padding:10px 0;">
            <summary style="cursor:pointer; display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                <strong><?= e($req['full_name'] ?: $req['username']) ?></strong>
                <span class="muted"><?= e($req['email']) ?></span>
                <span class="muted" style="font-size:0.85rem;">applied <?= e(fmtDateTime((string) $req['submitted_at'])) ?></span>
            </summary>
            <?php require __DIR__ . '/../includes/partials/access-request-answers.php'; ?>
            <div style="display:flex; gap:8px;">
                <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>"
                      data-confirm="Approve this request and enroll the student?" data-confirm-title="Approve request" data-confirm-button="Approve">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="decide_request">
                    <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                    <input type="hidden" name="decision" value="approved">
                    <button class="btn" type="submit"><i class="bi bi-check-lg"></i> Approve and enroll</button>
                </form>
                <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>"
                      data-confirm="Decline this request?" data-confirm-title="Decline request" data-confirm-button="Decline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="decide_request">
                    <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                    <input type="hidden" name="decision" value="declined">
                    <button class="btn btn-secondary" type="submit">Decline</button>
                </form>
            </div>
        </details>
    <?php endforeach; ?>

    <?php if ($decidedReqs !== []): ?>
        <details style="margin-top:12px;">
            <summary style="cursor:pointer;" class="muted">Reviewed applications (<?= e((string) count($decidedReqs)) ?>)</summary>
            <p class="muted" style="margin:10px 0 0;">What each of these students wrote, kept so a decision can be
                looked at again long after it was made.</p>
            <?php foreach ($decidedReqs as $req): ?>
                <?php $wasApproved = (string) $req['status'] === 'approved'; ?>
                <details style="border-bottom:1px solid #eee; padding:10px 0;">
                    <summary style="cursor:pointer; display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                        <strong><?= e($req['full_name'] ?: $req['username']) ?></strong>
                        <span class="muted"><?= e($req['email']) ?></span>
                        <span class="pill <?= $wasApproved ? 'pill-ok' : 'pill-risk' ?>"><?= e((string) $req['status']) ?></span>
                        <span class="muted" style="font-size:0.85rem;"><?= e(fmtDateTime((string) $req['decided_at'])) ?><?php
                            if (($req['decided_by_username'] ?? '') !== ''): ?> by <?= e((string) $req['decided_by_username']) ?><?php endif; ?></span>
                    </summary>
                    <p class="muted" style="margin:8px 0 0; font-size:0.85rem;">Applied <?= e(fmtDateTime((string) $req['submitted_at'])) ?>.</p>
                    <?php require __DIR__ . '/../includes/partials/access-request-answers.php'; ?>
                    <?php if (!$wasApproved): ?>
                        <?php // Approve only: declining an approved application would not
                              // remove the enrollment. Removal happens in the roster below. ?>
                        <form method="post" action="/courses/people.php?c=<?= e($courseToken) ?>"
                              data-confirm="Approve this application after all, and enroll the student?"
                              data-confirm-title="Approve request" data-confirm-button="Approve">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="decide_request">
                            <input type="hidden" name="request_id" value="<?= e((string) $req['id']) ?>">
                            <input type="hidden" name="decision" value="approved">
                            <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-check-lg"></i> Approve and enroll</button>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/partials/course-email-templates.php'; ?>
</div>
<?php else: ?>
    <?php // No access requests here, but the enrollment email still needs a home. ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-envelope-paper"></i> Enrollment email</h3>
        <?php require __DIR__ . '/../includes/partials/course-email-templates.php'; ?>
    </div>
<?php endif; ?>

<?php
// Keep the roster filter across the enroll/remove posts on this card.
$peopleQs = '?c=' . $courseToken . ($showDropped ? '&show=dropped' : '');
?>
<div class="card">
    <h3><i class="bi bi-people"></i> Enrolled students</h3>
    <form method="post" action="/courses/people.php<?= e($peopleQs) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="enroll_student">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="text" name="identifier" placeholder="Start typing a name, username, or email"
                   data-user-typeahead required>
        </div>
        <button class="btn" type="submit">Enroll</button>
    </form>

    <nav class="subnav" aria-label="Roster filter" style="margin-top:12px;">
        <a class="subnav-link<?= $showDropped ? '' : ' active' ?>"
           href="/courses/people.php?c=<?= e($courseToken) ?>">Enrolled
            (<?= e((string) (int) ($statusCounts['active'] ?? 0)) ?>)</a>
        <a class="subnav-link<?= $showDropped ? ' active' : '' ?>"
           href="/courses/people.php?c=<?= e($courseToken) ?>&amp;show=dropped">Include dropped
            (<?= e((string) $droppedCount) ?>)</a>
    </nav>

    <?php if ($enrollments === []): ?>
        <p class="muted" style="margin-top:12px;">
            <?= $showDropped ? 'Nobody has ever been enrolled in this course.' : 'No students are enrolled right now.' ?>
        </p>
    <?php endif; ?>
    <table style="width:100%; margin-top:12px; border-collapse:collapse;">
        <?php foreach ($enrollments as $en): ?>
            <?php $isActive = (string) $en['status'] === 'active'; ?>
            <tr style="border-bottom:1px solid #eee;<?= $isActive ? '' : ' opacity:0.65;' ?>">
                <td style="padding:6px 0;"><?= e($en['full_name'] ?: $en['username']) ?></td>
                <td class="muted"><?= e($en['email']) ?></td>
                <td>
                    <span class="pill <?= $isActive ? 'pill-ok' : 'pill-risk' ?>"><?= e((string) $en['status']) ?></span>
                </td>
                <td style="text-align:right;">
                    <div style="display:inline-flex; gap:8px; justify-content:flex-end;">
                        <?php if (Impersonation::canImpersonate($uid, (int) $en['user_id'])): ?>
                            <form method="post" action="/impersonate.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="start">
                                <input type="hidden" name="user_id" value="<?= e((string) $en['user_id']) ?>">
                                <button class="btn btn-secondary" type="submit" title="View the site as this student">
                                    <i class="bi bi-incognito"></i> Impersonate
                                </button>
                            </form>
                        <?php endif; ?>
                        <?php if ($isActive): ?>
                            <form method="post" action="/courses/people.php<?= e($peopleQs) ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="drop_student">
                                <input type="hidden" name="user_id" value="<?= e((string) $en['user_id']) ?>">
                                <button class="btn btn-secondary" type="submit">Remove</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
</div>

<script src="<?= e(asset('/assets/js/user-typeahead.js')) ?>"></script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
