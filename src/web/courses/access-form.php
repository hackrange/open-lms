<?php
/**
 * Application form editor: the questions a course asks someone who requests
 * access.
 *
 * Author: Tim Rice
 *
 * Every action re-resolves the course from its public token and re-checks
 * CourseService::canManage(). A question is addressed by its key, and
 * AccessFormService looks it up within this course only.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\AccessFormService;
use Lms\AccessFormTemplates;
use Lms\Security;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$course = CourseService::getByPublicId(is_string($_GET['c'] ?? null) ? $_GET['c'] : '');
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to edit this course.');
}
$courseToken = CourseService::publicId($course);
$selfUrl     = '/courses/access-form.php?c=' . $courseToken;

$error   = '';
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    // An absent key means "add"; a key that is not text is never read as one.
    if (isset($_POST['question_key']) && !is_string($_POST['question_key'])) {
        http_response_code(400);
        exit('That request is not valid.');
    }
    $key    = $_POST['question_key'] ?? '';

    if ($action === 'save_question') {
        $error = AccessFormService::save($course, $key, $_POST, $uid);
        if ($error === '') {
            flash('notice', 'Question saved.');
            redirect($selfUrl);
        }
        // Keep what the author typed on screen.
        $editing        = AccessFormService::checkQuestion($_POST)['question'];
        $editing['key'] = AccessFormService::find($course, $key) !== null ? $key : '';
    } elseif ($action === 'delete_question') {
        if (AccessFormService::delete($course, $key, $uid)) {
            flash('notice', 'Question deleted. Applications already sent keep their answers to it.');
        } else {
            flash('error', 'That question is no longer on this form.');
        }
        redirect($selfUrl);
    } elseif ($action === 'move_question') {
        $dir = is_string($_POST['dir'] ?? null) ? $_POST['dir'] : '';
        if (!AccessFormService::move($course, $key, $dir, $uid)) {
            flash('error', 'That question could not be moved.');
        }
        redirect($selfUrl);
    } elseif ($action === 'load_template') {
        $template = is_string($_POST['template'] ?? null) ? $_POST['template'] : '';
        if (!isset(AccessFormTemplates::NAMES[$template])) {
            flash('error', 'Choose a template from the list.');
        } elseif (!Security::confirmedByPhrase()) {
            flash('error', 'The form was not replaced: type ' . Security::CONFIRM_PHRASE
                . ' in the confirmation box to load a template.');
        } elseif (AccessFormService::loadTemplate($course, $template, $uid)) {
            flash('notice', 'The "' . AccessFormTemplates::NAMES[$template] . '" template is now this course\'s form.');
        } else {
            flash('error', 'The template could not be loaded. Please try again.');
        }
        redirect($selfUrl);
    } else {
        redirect($selfUrl);
    }
}

$messages  = takeFlash();
$notice    = $messages['notice'];
$error     = $error !== '' ? $error : $messages['error'];
$questions = AccessFormService::questions($course);

// Prefill from the question, and only when it belongs to this course.
if ($editing === null && is_string($_GET['edit'] ?? null)) {
    $editing = AccessFormService::find($course, $_GET['edit']);
}
$editing ??= ['key' => '', 'label' => '', 'help' => '', 'section' => '', 'type' => 'textarea',
    'required' => true, 'enabled' => true, 'choices' => []];

$requestsOn   = (int) ($course['allow_access_request'] ?? 0) === 1;
$enabledCount = count(array_filter($questions, static fn (array $q): bool => $q['enabled']));
$atLimit      = count($questions) >= AccessFormService::MAX_QUESTIONS;

$pageTitle   = 'Application form: ' . $course['title'];
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<p>
    <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-arrow-left"></i> Back to the course editor
    </a>
    <a class="btn btn-secondary" href="/courses/people.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-people"></i> Review access requests
    </a>
</p>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><i class="bi bi-exclamation-triangle"></i> <?= e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
    <div class="alert alert-success"><i class="bi bi-check2-circle"></i> <?= e($notice) ?></div>
<?php endif; ?>

<div class="alert alert-info">
    <i class="bi bi-info-circle"></i>
    <?php if (!$requestsOn): ?>
        Access requests are switched off for this course, so nobody sees this form yet. Switch on
        "Let students request access with an application form" in the course editor to use it.
    <?php elseif ($enabledCount === 0): ?>
        No question is enabled, so an applicant sends a request without answering anything.
    <?php else: ?>
        An applicant answers the <?= e((string) $enabledCount) ?> enabled
        question<?= $enabledCount === 1 ? '' : 's' ?> below, in this order.
    <?php endif; ?>
    Changing the form never changes an application that was already sent.
</div>

<?php require __DIR__ . '/../includes/partials/access-form-question-editor.php'; ?>
<?php require __DIR__ . '/../includes/partials/access-form-question-list.php'; ?>

<div class="card">
    <h3><i class="bi bi-file-earmark-text"></i> Load a template</h3>
    <p class="muted" style="margin-top:0;">Replace every question on this form with a ready-made set, then
        edit it to suit. Applications already sent are kept as they are.</p>
    <form method="post" action="<?= e($selfUrl) ?>" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;"
          data-confirm="Replace all of this course's application questions with the chosen template? The current questions are deleted. Applications already sent are not changed."
          data-confirm-title="Load a template" data-confirm-button="Replace the form" data-confirm-danger
          data-confirm-phrase="<?= e(Security::CONFIRM_PHRASE) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="load_template">
        <div class="form-group" style="margin:0;">
            <label for="template">Template</label>
            <select class="form-control" id="template" name="template">
                <?php foreach (AccessFormTemplates::NAMES as $templateId => $templateName): ?>
                    <option value="<?= e($templateId) ?>"><?= e($templateName) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-danger" type="submit"><i class="bi bi-arrow-repeat"></i> Load template</button>
    </form>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
