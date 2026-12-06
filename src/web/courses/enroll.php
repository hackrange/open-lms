<?php
/**
 * Signup / enrollment form behind a course's shareable link. A new visitor
 * creates an account and is enrolled once their email is verified; an existing
 * user signs in and enrolls. While enrollment is closed, either can ask to be
 * emailed when it opens.
 *
 * Author: Tim Rice
 *
 * Public by design: the URL token is the only thing that names the course.
 * Every write acts on the session user, never on an id from the client.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Config;
use Lms\CourseService;
use Lms\Registration;
use Lms\Security;
use Lms\SignupLinkService;
use Lms\Turnstile;

$token  = (string) ($_GET['t'] ?? '');
$course = SignupLinkService::courseForToken($token);

if ($course === null) {
    http_response_code(404);
    $pageTitle    = 'Signup / Enrollment form';
    $authSubtitle = 'Signup / Enrollment form';
    require __DIR__ . '/../includes/layout/auth-header.php';
    ?>
    <div class="alert alert-info">This signup link is no longer active. Please contact whoever shared it with you.</div>
    <p style="text-align:center;"><a href="/auth/login.php">Go to sign in</a></p>
    <?php
    require __DIR__ . '/../includes/layout/auth-footer.php';
    exit;
}

$selfPath      = SignupLinkService::path($course);
$isOpen        = CourseService::enrollmentOpen($course);
$user          = Auth::currentUser();
$uid           = $user !== null ? (int) $user['id'] : 0;
$signupEnabled = (bool) Config::get('auth.signup.enabled', false) && Auth::localLoginEnabled();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'enroll' && $user !== null) {
        $outcome = SignupLinkService::admit($uid, $course);
        // A closed window redraws this page with the waiting-list state.
        redirect($outcome === 'waiting' ? $selfPath : courseUrl($course), 303);
    }

    if ($action === 'signup' && $user === null && $signupEnabled) {
        $result = Registration::submitForm($_POST);
        if ($result['status'] === 'ok') {
            SignupLinkService::rememberSignup((int) $result['user_id'], (int) $course['id']);
            redirect('/auth/verify-otp.php?email=' . urlencode(strtolower(trim((string) ($_POST['email'] ?? '')))), 303);
        }
        if ($result['status'] === 'exists') {
            // Existing account: sign in and come straight back here.
            $_SESSION['intended_url'] = $selfPath;
            redirect('/auth/login.php?exists=1', 303);
        }
        $error = $result['message'];
    }
}

// Signing in from here should come back here, not to the dashboard.
if ($user === null) {
    $_SESSION['intended_url'] = $selfPath;
}

$hours = CourseService::formatHours($course['certificate_hours'] ?? null);

$pageTitle     = 'Signup / Enrollment form';
$authSubtitle  = 'Signup / Enrollment form';
$authCardClass = 'auth-card-wide';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<div class="enroll-course">
    <h2><?= e($course['title']) ?></h2>
    <?php if ($hours !== null): ?>
        <p class="enroll-meta"><i class="bi bi-clock"></i> <?= e($hours) ?> hours</p>
    <?php endif; ?>
    <?php if (trim((string) ($course['summary'] ?? '')) !== ''): ?>
        <p style="margin:0 0 8px;"><strong><?= e($course['summary']) ?></strong></p>
    <?php endif; ?>
    <?php if (trim((string) ($course['description'] ?? '')) !== ''): ?>
        <div class="enroll-desc"><?= nl2br(e($course['description'])) ?></div>
    <?php endif; ?>
</div>

<?php if (!$isOpen): ?>
    <div class="alert alert-info">
        <i class="bi bi-hourglass-split"></i> <?= nl2br(e(CourseService::enrollmentClosedMessage($course))) ?>
    </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($user !== null): ?>
    <?php // Signed in: enroll (or join the waiting list) as yourself. ?>
    <p class="muted" style="margin:0 0 12px;">
        Signed in as <strong><?= e((string) (($user['full_name'] ?? '') ?: $user['username'])) ?></strong>.
        <a href="/auth/logout.php">Not you?</a>
    </p>
    <?php if (CourseService::canViewContent($uid, $course)): ?>
        <div class="alert alert-success"><i class="bi bi-check-circle"></i> You are already enrolled in this course.</div>
        <a class="btn btn-block" href="<?= e(courseUrl($course)) ?>"><i class="bi bi-play-circle"></i> Go to the course</a>
    <?php elseif ($isOpen): ?>
        <form method="post" action="<?= e($selfPath) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="enroll">
            <button class="btn btn-block" type="submit"><i class="bi bi-plus-lg"></i> Enroll in this course</button>
        </form>
    <?php else: ?>
        <?php
        $eaReturn = $selfPath;
        require __DIR__ . '/../includes/partials/enrollment-alert-button.php';
        ?>
    <?php endif; ?>
<?php else: ?>
    <?php // Signed out: create an account here, or sign in with one you have. ?>
    <?php if ($signupEnabled): ?>
        <h3 style="margin:0 0 4px;">New here? Create your account</h3>
        <p class="muted" style="margin:0 0 14px;">
            <?= $isOpen
                ? 'Once you confirm your email address, you are enrolled and ready to start.'
                : 'Once you confirm your email address, we will email you when enrollment opens.' ?>
        </p>
        <form method="post" action="<?= e($selfPath) ?>" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="signup">
            <div style="display:flex; gap:12px; flex-wrap:wrap;">
                <div class="form-group" style="flex:1; min-width:160px;">
                    <label for="first_name">First name</label>
                    <input class="form-control" type="text" id="first_name" name="first_name"
                           value="<?= e($_POST['first_name'] ?? '') ?>" required>
                </div>
                <div class="form-group" style="flex:1; min-width:160px;">
                    <label for="last_name">Last name</label>
                    <input class="form-control" type="text" id="last_name" name="last_name"
                           value="<?= e($_POST['last_name'] ?? '') ?>" required>
                </div>
            </div>
            <div class="form-group">
                <label for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email"
                       value="<?= e($_POST['email'] ?? '') ?>" required>
                <small class="muted">Your email address is also your sign-in name.</small>
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password" required autocomplete="new-password">
                <small class="muted">At least 12 characters. Avoid common or previously-breached passwords.</small>
            </div>
            <?= Turnstile::widget() ?>
            <button class="btn btn-block" type="submit">
                <i class="bi bi-person-plus"></i> <?= $isOpen ? 'Create account and enroll' : 'Create account' ?>
            </button>
        </form>
        <?= Turnstile::scriptTag() ?>
        <div class="enroll-divider">Already have an account?</div>
    <?php endif; ?>
    <a class="btn <?= $signupEnabled ? 'btn-secondary' : '' ?> btn-block" href="/auth/login.php">
        <i class="bi bi-box-arrow-in-right"></i> Sign in to <?= $isOpen ? 'enroll' : 'get notified' ?>
    </a>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
