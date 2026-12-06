<?php
/**
 * Request access to an invitation-only course: the applicant survey, and the
 * confirmation shown once it is in review.
 *
 * Author: Tim Rice
 *
 * The request is always recorded against the session user, for the course
 * named by its public id. AccessRequestService validates every answer.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\AccessRequestService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque public id, not the sequential course id.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null || !AccessRequestService::openFor($course)) {
    http_response_code(404);
    exit('Course not found.');
}
$courseToken = CourseService::publicId($course);

if (CourseService::canViewContent($uid, $course)) {
    redirect(courseUrl($course));
}

$existing = AccessRequestService::forUser($uid, (int) $course['id']);
$window   = AccessRequestService::submissionWindow($existing);
$answers  = is_array($existing['answers'] ?? null) ? $existing['answers'] : [];
$errors   = [];
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    if (!$window['allowed']) {
        $formError = $window['reason'];
    } else {
        $checked = AccessRequestService::validate($_POST);
        $answers = $checked['answers'];
        $errors  = $checked['errors'];
        if ($errors === []) {
            if (AccessRequestService::submit($uid, $course, $answers)) {
                redirect('/courses/request-access.php?c=' . $courseToken . '&submitted=1');
            }
            $formError = 'Your application could not be recorded. Please try again.';
        } else {
            $formError = 'Please answer every required question.';
        }
    }
    // Re-read the request state after a rejected submission.
    $existing = AccessRequestService::forUser($uid, (int) $course['id']);
    $window   = AccessRequestService::submissionWindow($existing);
}

$pending   = $existing !== null && $existing['status'] === 'pending';
$justSent  = $pending && !empty($_GET['submitted']);

$pageTitle   = 'Request access: ' . $course['title'];
$currentPage = 'catalog';
require __DIR__ . '/../includes/layout/header.php';
?>

<p class="muted">
    <a href="<?= e(courseUrl($course)) ?>"><i class="bi bi-arrow-left"></i> Back to <?= e($course['title']) ?></a>
</p>

<?php if ($justSent): ?>
    <div class="alert alert-success"><i class="bi bi-check-circle"></i> Your application has been sent.</div>
<?php endif; ?>

<?php if ($pending): ?>
    <div class="card">
        <h3><i class="bi bi-hourglass-split"></i> We are reviewing your application</h3>
        <p>Thank you for applying to <strong><?= e($course['title']) ?></strong>. Your answers are with the
            instructor team, and we will email you at <strong><?= e((string) ($user['email'] ?? '')) ?></strong>
            once a decision has been made.</p>
        <p class="muted">Submitted <?= e(fmtDateTime((string) $existing['submitted_at'])) ?>.</p>
        <p><a class="btn btn-secondary" href="/courses/catalog.php">Browse the catalog</a></p>
    </div>
<?php elseif (!$window['allowed']): ?>
    <div class="card">
        <h3><i class="bi bi-info-circle"></i> Application closed</h3>
        <p><?= e($window['reason']) ?></p>
        <p class="muted">Get in touch with your instructor if you believe this is a mistake.</p>
        <p><a class="btn btn-secondary" href="/courses/catalog.php">Browse the catalog</a></p>
    </div>
<?php else: ?>

    <?php if ($formError !== ''): ?>
        <div class="alert alert-error"><?= e($formError) ?></div>
    <?php endif; ?>

    <div class="card">
        <h3><i class="bi bi-envelope-paper"></i> Request access to <?= e($course['title']) ?></h3>
        <p class="muted">
            This course is by invitation. Tell us a little about yourself and what you want out of it,
            and the instructor team will review your application.
        </p>

        <form method="post" action="/courses/request-access.php?c=<?= e($courseToken) ?>">
            <?= csrfField() ?>

            <?php $section = ''; ?>
            <?php foreach (AccessRequestService::questions() as $q): ?>
                <?php
                $key      = (string) $q['key'];
                $type     = (string) $q['type'];
                $value    = (string) ($answers[$key] ?? '');
                $required = ($q['required'] ?? true) === true;
                $invalid  = isset($errors[$key]);
                ?>

                <?php if ((string) $q['section'] !== $section): ?>
                    <?php $section = (string) $q['section']; ?>
                    <h4 style="margin:22px 0 4px;"><?= e(AccessRequestService::SECTIONS[$section] ?? '') ?></h4>
                    <?php if ($section === 'domains'): ?>
                        <p class="muted" style="margin-top:0;">
                            Rate your own experience in each area from 0 (no exposure) to 10 (expert).
                            There is no wrong answer: this tells us where to start you.
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="form-group">
                    <label for="q_<?= e($key) ?>">
                        <?= e((string) $q['label']) ?><?= $required ? '' : ' <span class="muted">(optional)</span>' ?>
                    </label>

                    <?php if ($type === 'textarea'): ?>
                        <textarea class="form-control" id="q_<?= e($key) ?>" name="<?= e($key) ?>" rows="4"
                                  maxlength="<?= e((string) ($q['max'] ?? 2000)) ?>"
                                  <?= $required ? 'required' : '' ?>><?= e($value) ?></textarea>

                    <?php elseif ($type === 'yesno'): ?>
                        <div style="display:flex; gap:18px; margin-top:4px;">
                            <?php foreach (AccessRequestService::optionsFor($q) as $optValue => $optLabel): ?>
                                <label style="font-weight:normal;">
                                    <input type="radio" name="<?= e($key) ?>" value="<?= e((string) $optValue) ?>"
                                           <?= $value === (string) $optValue ? 'checked' : '' ?>
                                           <?= $required ? 'required' : '' ?>>
                                    <?= e($optLabel) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>

                    <?php else: ?>
                        <select class="form-control" id="q_<?= e($key) ?>" name="<?= e($key) ?>"
                                <?= $required ? 'required' : '' ?>>
                            <option value="">Choose one</option>
                            <?php foreach (AccessRequestService::optionsFor($q) as $optValue => $optLabel): ?>
                                <option value="<?= e((string) $optValue) ?>"
                                    <?= $value === (string) $optValue ? 'selected' : '' ?>><?= e($optLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>

                    <?php if (!empty($q['help'])): ?>
                        <small class="muted"><?= e((string) $q['help']) ?></small>
                    <?php endif; ?>
                    <?php if ($invalid): ?>
                        <small style="color:#8b0500;"><?= e($errors[$key]) ?></small>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <button class="btn" type="submit"><i class="bi bi-send"></i> Submit application</button>
        </form>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
