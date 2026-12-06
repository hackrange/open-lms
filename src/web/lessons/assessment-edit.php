<?php
/**
 * Assessment question editor for quiz, exam, survey, and assignment lessons.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\CourseService;
use Lms\LessonService;
use Lms\AssessmentService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to edit this lesson.');
}
$lessonId = (int) $lesson['id'];
$lessonToken = LessonService::publicId($lesson);
$type     = (string) $lesson['lesson_type'];

// Content lessons a question can name as its "Study" link, keyed by id.
$studyLessons = [];
foreach (Database::run(
    'SELECT l.id, l.title, ch.title AS chapter
       FROM lessons l JOIN course_chapters ch ON ch.id = l.chapter_id
      WHERE l.course_id = ? AND l.lesson_type IN ("text","video","pdf","multimedia","presentation","audio")
      ORDER BY ch.position, l.position',
    [(int) $lesson['course_id']]
)->fetchAll() as $sl) {
    $studyLessons[(int) $sl['id']] = $sl['chapter'] . ' — ' . $sl['title'];
}
/** Posted study-lesson id, or null when it is not in this course's list. */
$postedRemediation = static function () use ($studyLessons): ?int {
    $id = (int) ($_POST['remediation_lesson_id'] ?? 0);
    return isset($studyLessons[$id]) ? $id : null;
};
$studySelect = static function (?int $selected) use ($studyLessons): void {
    echo '<select class="form-control" name="remediation_lesson_id" style="max-width:560px;">';
    echo '<option value="0">&mdash; none &mdash;</option>';
    foreach ($studyLessons as $id => $label) {
        echo '<option value="' . (int) $id . '"' . ($selected === $id ? ' selected' : '') . '>'
           . e((string) $label) . '</option>';
    }
    echo '</select>';
};

/** Object-level check: the question must belong to this lesson. */
$ownsQuestion = static function (int $qid) use ($lessonId): bool {
    $q = AssessmentService::getQuestion($qid);
    return $q !== null && (int) $q['lesson_id'] === $lessonId;
};

/** Build an options array from posted fields for the given question type. */
$optionsFromPost = static function (string $qtype): array {
    if ($qtype === 'true_false') {
        // Nothing chosen saves no correct answer, which the editor then flags.
        $correct = (string) ($_POST['tf_correct'] ?? '');
        return [
            ['label' => 'True',  'is_correct' => $correct === 'true'],
            ['label' => 'False', 'is_correct' => $correct === 'false'],
        ];
    }
    if ($qtype === 'short_text') {
        $out = [];
        foreach ((array) ($_POST['accept'] ?? []) as $label) {
            $out[] = ['label' => (string) $label, 'is_correct' => true];
        }
        return $out;
    }
    if (in_array($qtype, ['single_choice', 'multiple_choice'], true)) {
        $labels  = (array) ($_POST['opt_label'] ?? []);
        $correct = array_map('strval', (array) ($_POST['opt_correct'] ?? []));
        $out = [];
        foreach ($labels as $i => $label) {
            if (trim((string) $label) === '') {
                continue;
            }
            // Column limit is 500 characters.
            $out[] = ['label' => mb_substr(trim((string) $label), 0, 500), 'is_correct' => in_array((string) $i, $correct, true)];
        }
        return $out;
    }
    return [];
};

/** Posted points as a number; anything that is not a number fails validation. */
$postedPoints = static function (): float {
    $raw = $_POST['points'] ?? '1';
    return is_string($raw) && is_numeric(trim($raw)) ? (float) trim($raw) : NAN;
};

$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_question') {
        $qtype  = (string) ($_POST['qtype'] ?? '');
        $prompt = is_string($_POST['prompt'] ?? null) ? trim($_POST['prompt']) : '';
        $points = $postedPoints();
        // Only surveys use "required"; graded questions store true.
        $required = $type === 'survey' ? !empty($_POST['required']) : true;
        if (!isset(AssessmentService::QTYPES[$qtype]) || $prompt === '') {
            $error = 'Choose a type and enter a prompt.';
        } elseif (($error = (string) AssessmentService::questionError($prompt, $points)) === '') {
            $qid = AssessmentService::addQuestion($lessonId, $qtype, $prompt, $points, $required, $postedRemediation());
            if ($qtype === 'true_false') {
                AssessmentService::setOptions($qid, [
                    ['label' => 'True', 'is_correct' => false],
                    ['label' => 'False', 'is_correct' => false],
                ]);
            }
            $notice = 'Question added.';
        }
    }

    if ($action === 'update_question' && $ownsQuestion((int) ($_POST['question_id'] ?? 0))) {
        $qid = (int) $_POST['question_id'];
        $required = $type === 'survey' ? !empty($_POST['required']) : true;
        $prompt  = is_string($_POST['prompt'] ?? null) ? trim($_POST['prompt']) : '';
        $points  = $postedPoints();
        $q       = AssessmentService::getQuestion($qid);
        $options = $q && $q['qtype'] !== 'essay' ? $optionsFromPost((string) $q['qtype']) : null;
        $error   = (string) (AssessmentService::questionError($prompt, $points)
            ?? ($options !== null ? AssessmentService::optionsError($options) : null));
        if ($error === '') {
            AssessmentService::updateQuestion($qid, $prompt, $points, $required, $postedRemediation());
            if ($options !== null) {
                AssessmentService::setOptions($qid, $options);
            }
            // Keep existing results consistent with the new answer key or points.
            $regraded = AssessmentService::regradeLesson($lessonId);
            $notice = 'Question saved.'
                . ($regraded > 0 ? ' ' . $regraded . ' existing submission' . ($regraded === 1 ? '' : 's') . ' regraded.' : '');
        }
    }

    if ($action === 'delete_question' && $ownsQuestion((int) ($_POST['question_id'] ?? 0))) {
        AssessmentService::deleteQuestion((int) $_POST['question_id']);
        $regraded = AssessmentService::regradeLesson($lessonId);
        $notice = 'Question deleted.'
            . ($regraded > 0 ? ' ' . $regraded . ' existing submission' . ($regraded === 1 ? '' : 's') . ' regraded.' : '');
    }

    if ($action === 'move_question' && $ownsQuestion((int) ($_POST['question_id'] ?? 0))) {
        $dir = ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
        AssessmentService::moveQuestion($lessonId, (int) $_POST['question_id'], $dir);
        $notice = 'Question moved.';
    }
}

$questions = AssessmentService::listQuestions($lessonId);

$pageTitle   = 'Questions: ' . $lesson['title'];
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<p class="muted">
    <a href="/lessons/edit.php?c=<?= e($lessonToken) ?>"><i class="bi bi-arrow-left"></i> Back to lesson</a>
</p>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> Add a question</h3>
    <form method="post" action="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_question">
        <div class="form-group">
            <label for="qtype">Type</label>
            <select class="form-control" id="qtype" name="qtype">
                <?php foreach (AssessmentService::QTYPES as $k => $label): ?>
                    <option value="<?= e($k) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group"><label for="prompt">Prompt</label>
            <textarea class="form-control" id="prompt" name="prompt" rows="2" required></textarea></div>
        <?php if ($type === 'survey'): ?>
            <div class="form-group">
                <label style="font-weight:normal;"><input type="checkbox" name="required" value="1" checked> Required (the learner must answer this to finish the survey)</label>
            </div>
        <?php else: ?>
            <div class="form-group"><label for="points">Points</label>
                <input class="form-control" type="number" step="0.5" min="0" id="points" name="points" value="1"></div>
            <?php if ($studyLessons !== []): ?>
                <div class="form-group"><label>Study lesson for a wrong answer (optional)</label>
                    <?php $studySelect(null); ?>
                    <span class="muted" style="font-size:0.82rem;">Shown as a "Study this" link on the results page when a learner gets this question wrong.</span></div>
            <?php endif; ?>
        <?php endif; ?>
        <button class="btn" type="submit">Add question</button>
    </form>
</div>

<?php foreach ($questions as $i => $q): ?>
    <?php $qtype = (string) $q['qtype']; $correctIds = array_column(array_filter($q['options'], fn ($o) => (int) $o['is_correct'] === 1), 'id'); ?>
    <?php $needsCorrect = $type !== 'survey' && $correctIds === []
        && in_array($qtype, ['single_choice', 'multiple_choice', 'true_false', 'short_text'], true); ?>
    <div class="card" style="margin-bottom:16px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <strong>Q<?= e((string) ($i + 1)) ?> &middot; <?= e(AssessmentService::QTYPES[$qtype]) ?>
                <span class="muted"><?= $type === 'survey'
                    ? ((int) ($q['required'] ?? 1) === 1 ? 'Required' : 'Optional')
                    : e((string) $q['points']) . ' pts' ?></span></strong>
            <span style="display:flex; gap:4px;">
                <?php if ($i > 0): ?>
                <form method="post" action="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="move_question">
                    <input type="hidden" name="dir" value="up">
                    <input type="hidden" name="question_id" value="<?= e((string) $q['id']) ?>">
                    <button class="btn btn-secondary" type="submit" title="Move up"><i class="bi bi-arrow-up"></i></button>
                </form>
                <?php endif; ?>
                <?php if ($i < count($questions) - 1): ?>
                <form method="post" action="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="move_question">
                    <input type="hidden" name="dir" value="down">
                    <input type="hidden" name="question_id" value="<?= e((string) $q['id']) ?>">
                    <button class="btn btn-secondary" type="submit" title="Move down"><i class="bi bi-arrow-down"></i></button>
                </form>
                <?php endif; ?>
            </span>
        </div>
        <?php if ($needsCorrect): ?>
            <div class="alert alert-error" style="margin-bottom:10px;">
                No correct answer is set, so this question cannot award points. Mark the correct
                answer<?= in_array($qtype, ['multiple_choice', 'short_text'], true) ? '(s)' : '' ?> below.
            </div>
        <?php endif; ?>
        <form method="post" action="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_question">
            <input type="hidden" name="question_id" value="<?= e((string) $q['id']) ?>">
            <div class="form-group" style="margin-top:8px;">
                <textarea class="form-control" name="prompt" rows="2" required><?= e((string) $q['prompt']) ?></textarea>
            </div>
            <?php if ($type === 'survey'): ?>
                <div class="form-group">
                    <label style="font-weight:normal;"><input type="checkbox" name="required" value="1" <?= (int) ($q['required'] ?? 1) === 1 ? 'checked' : '' ?>> Required (the learner must answer this to finish the survey)</label>
                </div>
            <?php else: ?>
                <div class="form-group"><label>Points</label>
                    <input class="form-control" type="number" step="0.5" min="0" name="points" value="<?= e((string) $q['points']) ?>" style="max-width:120px;"></div>
                <?php if ($studyLessons !== []): ?>
                    <div class="form-group"><label>Study lesson for a wrong answer (optional)</label>
                        <?php $studySelect($q['remediation_lesson_id'] !== null ? (int) $q['remediation_lesson_id'] : null); ?></div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($qtype === 'true_false'): ?>
                <?php if ($type === 'survey'): ?>
                    <p class="muted">Learners choose True or False. A survey has no correct answer.</p>
                <?php else: ?>
                    <div class="form-group">
                        <label>Correct answer</label>
                        <?php $tfCorrect = ''; foreach ($q['options'] as $o) { if ((int) $o['is_correct'] === 1) { $tfCorrect = strtolower((string) $o['label']); } } ?>
                        <label style="font-weight:normal; margin-right:16px;"><input type="radio" name="tf_correct" value="true" <?= $tfCorrect === 'true' ? 'checked' : '' ?>> True</label>
                        <label style="font-weight:normal;"><input type="radio" name="tf_correct" value="false" <?= $tfCorrect === 'false' ? 'checked' : '' ?>> False</label>
                    </div>
                <?php endif; ?>

            <?php elseif (in_array($qtype, ['single_choice', 'multiple_choice'], true)): ?>
                <div class="form-group">
                    <label>Options <?= $type === 'survey' ? '' : '(check the correct one' . ($qtype === 'multiple_choice' ? '(s)' : '') . ')' ?></label>
                    <?php
                    $opts = $q['options'];
                    for ($r = 0; $r < 6; $r++):
                        $o = $opts[$r] ?? null;
                        $inputType = $qtype === 'single_choice' ? 'radio' : 'checkbox';
                    ?>
                        <div style="display:flex; gap:8px; align-items:center; margin-bottom:6px;">
                            <?php if ($type !== 'survey'): ?>
                                <input type="<?= e($inputType) ?>" name="opt_correct<?= $qtype === 'multiple_choice' ? '[]' : '' ?>"
                                       value="<?= e((string) $r) ?>" <?= ($o && (int) $o['is_correct'] === 1) ? 'checked' : '' ?>>
                            <?php endif; ?>
                            <input class="form-control" type="text" name="opt_label[<?= e((string) $r) ?>]"
                                   value="<?= e($o['label'] ?? '') ?>" placeholder="Option <?= e((string) ($r + 1)) ?>">
                        </div>
                    <?php endfor; ?>
                </div>

            <?php elseif ($qtype === 'short_text'): ?>
                <?php if ($type === 'survey'): ?>
                    <p class="muted">Learners type a short free-text response.</p>
                <?php else: ?>
                    <div class="form-group">
                        <label>Accepted answers (case-insensitive)</label>
                        <?php $accept = array_values(array_map(fn ($o) => $o['label'], $q['options'])); for ($r = 0; $r < 4; $r++): ?>
                            <input class="form-control" type="text" name="accept[]" value="<?= e($accept[$r] ?? '') ?>"
                                   placeholder="Accepted answer <?= e((string) ($r + 1)) ?>" style="margin-bottom:6px;">
                        <?php endfor; ?>
                    </div>
                <?php endif; ?>

            <?php else: /* essay */ ?>
                <p class="muted"><?= $type === 'survey' ? 'Learners type a free-text response.' : 'Essay answers are graded by an instructor.' ?></p>
            <?php endif; ?>

            <button class="btn" type="submit">Save question</button>
        </form>

        <form method="post" action="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>"
              data-confirm="Delete this question? This cannot be undone." data-confirm-title="Delete question"
              data-confirm-button="Delete" data-confirm-danger style="margin-top:8px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="delete_question">
            <input type="hidden" name="question_id" value="<?= e((string) $q['id']) ?>">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-trash"></i> Delete</button>
        </form>
    </div>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
