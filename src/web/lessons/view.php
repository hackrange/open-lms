<?php
/**
 * Lesson viewer: enforces course access, renders the lesson through its
 * per-type include, tracks progress and offers Previous / Next navigation.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\LessonService;
use Lms\CertificateService;
use Lms\DripService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this lesson.');
}
$canManage = CourseService::canManage($uid, $course);
if (!$canManage && $lesson['status'] !== 'published') {
    http_response_code(403);
    exit('This lesson is not available.');
}

// A manager can walk the lesson as a learner would (no progress recorded).
$previewing = $canManage && !empty($_GET['preview']);
$asManager  = $canManage && !$previewing;
$previewQs  = $previewing ? '&preview=1' : '';

// Drip release: the lesson's chapter must have unlocked for this learner.
if (!$canManage && !DripService::lessonUnlocked($uid, $lesson)) {
    $status = DripService::chapterStatus($uid, (int) $lesson['course_id'])[(int) $lesson['chapter_id']] ?? null;
    http_response_code(403);
    $when = DripService::lockedLabel($status);
    exit('This lesson is not available yet. ' . htmlspecialchars($when, ENT_QUOTES));
}

$courseId = (int) $course['id'];
$courseToken = CourseService::publicId($course);
$lessonId = (int) $lesson['id'];
$lessonToken = LessonService::publicId($lesson);
$nav      = LessonService::neighbors($courseId, $lessonId, !$asManager);

// When the next lesson is still drip-locked, advancing lands on the course page.
$nextLocked = false;
if (!$canManage && $nav['next'] !== null) {
    $nextLesson = LessonService::getById($nav['next']);
    $nextLocked = $nextLesson !== null && !DripService::lessonUnlocked($uid, $nextLesson);
}

// Managers, editing or previewing, never record progress.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $manualLesson = !in_array((string) $lesson['lesson_type'], ['quiz', 'exam', 'survey', 'assignment'], true);
    // Assessments complete through a graded submission only; a posted
    // action=complete must never pass one.
    $completeBlocked = !$canManage ? LessonService::completionBlocker($uid, $lesson) : null;
    if (($_POST['action'] ?? '') === 'complete' && !$canManage && $manualLesson && $completeBlocked !== null) {
        // Still refused; the lesson page says why.
        flash('error', $completeBlocked);
        redirect(lessonUrl($lesson));
    }
    if (($_POST['action'] ?? '') === 'complete' && !$canManage && $manualLesson) {
        LessonService::markProgress($uid, $lesson, 'completed');
        CertificateService::recordIfComplete($uid, $course);
        // "stay" completes in place, e.g. after a video ends.
        if (!empty($_POST['stay'])) {
            redirect(lessonUrl($lesson));
        }
        if ($nav['next'] !== null && !$nextLocked) {
            redirect(lessonUrl($nav['next']));
        }
        redirect('/courses/view.php?c=' . $courseToken . '&completed=1');
    }
    if (($_POST['action'] ?? '') === 'uncomplete' && !$canManage && $manualLesson) {
        LessonService::markProgress($uid, $lesson, 'in_progress');
        CertificateService::revokeIfIncomplete($uid, $course);
        redirect(lessonUrl($lesson));
    }
} elseif (!$canManage) {
    $current = LessonService::progressForCourse($uid, $courseId)[$lessonId] ?? '';
    if ($current !== 'completed') {
        // Opening a meetup page counts as completing it.
        if ((string) $lesson['lesson_type'] === 'meetup') {
            LessonService::markProgress($uid, $lesson, 'completed');
            CertificateService::recordIfComplete($uid, $course);
        } else {
            LessonService::markProgress($uid, $lesson, 'in_progress');
        }
    }
}

$content  = LessonService::content($lesson);
\Lms\MediaService::syncLessonRefs($lessonId, (string) ($lesson['content'] ?? ''));
$type     = (string) $lesson['lesson_type'];
// Filled by the renderer with the glossary entries it linked.
$glossaryUsed = [];
$progress = LessonService::courseProgress($uid, $courseId);
$lessonCompleted = (LessonService::progressForCourse($uid, $courseId)[$lessonId] ?? '') === 'completed';

$pageTitle   = $lesson['title'];
$currentPage = '';
// Sidebar course context.
$navCourse    = $course;
$navLessonId  = $lessonId;
$navPreviewQs = $previewQs;
// Only lessons that can hold a video may load the Cast SDK.
if (in_array($type, ['video', 'multimedia'], true)) {
    Security::allowScriptHost(\Lms\MediaCastService::SDK_HOST);
}
require __DIR__ . '/../includes/layout/header.php';
?>

<?php $lessonFlash = takeFlash(); ?>
<?php if ($lessonFlash['error'] !== ''): ?>
    <div class="alert alert-warning" role="alert"><i class="bi bi-exclamation-triangle"></i> <?= e($lessonFlash['error']) ?></div>
<?php endif; ?>
<?php if ($lessonFlash['notice'] !== ''): ?>
    <div class="alert alert-info" role="status"><?= e($lessonFlash['notice']) ?></div>
<?php endif; ?>

<?php if ($previewing): ?>
    <div class="alert alert-info" style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
        <span><i class="bi bi-eye"></i> Previewing as a learner. Progress is not recorded.</span>
        <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e($courseToken) ?>">Exit preview</a>
    </div>
<?php endif; ?>

<div style="display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:10px; flex-wrap:wrap;">
    <a class="muted" href="/courses/view.php?c=<?= e($courseToken) ?><?= $previewQs ?>">
        <i class="bi bi-arrow-left"></i> <?= e($course['title']) ?>
    </a>
    <span class="muted">Lesson <?= e((string) ($nav['index'] + 1)) ?> of <?= e((string) $nav['total']) ?></span>
</div>

<?php
// No course search on quizzes or exams: it would undermine the assessment.
if (!in_array($type, ['quiz', 'exam'], true)) {
    require __DIR__ . '/../includes/partials/course-search-box.php';
}
?>

<div class="progress-bar" title="<?= e((string) $progress['percent']) ?>% complete" style="margin-bottom:18px;">
    <div class="progress-fill" style="width:<?= e((string) $progress['percent']) ?>%;"></div>
</div>

<div class="card" id="lessonContent">
    <?php
    $typeFile = __DIR__ . '/types/' . $type . '.php';
    if (isset(LessonService::TYPES[$type]) && is_file($typeFile)) {
        require $typeFile;   // renders using $lesson, $content, $course, $canManage
    } else {
        echo '<div class="alert alert-info"><i class="bi bi-hourglass-split"></i> This lesson type ('
           . e(LessonService::TYPES[$type] ?? $type)
           . ') is not available yet.</div>';
    }
    ?>
</div>

<?php require __DIR__ . '/../includes/partials/lesson-downloads.php'; ?>

<?php
// Assessment lessons complete via submission, not a manual button.
$isAssessment = in_array($type, ['quiz', 'exam', 'survey', 'assignment'], true);
// A hands-on exam has no manual control until it is passed.
$passOnly = $type === 'rhel_exam' && !$canManage && LessonService::completionBlocker($uid, $lesson) !== null;
$isAssessment = $isAssessment || $passOnly;
?>
<div class="lesson-nav" style="display:flex; align-items:center; justify-content:space-between; gap:12px; margin-top:18px; flex-wrap:wrap;">
    <div>
        <?php if ($nav['prev'] !== null): ?>
            <a class="btn btn-secondary" href="<?= e(lessonUrl($nav['prev'], $previewQs)) ?>">
                <i class="bi bi-arrow-left"></i> Previous
            </a>
        <?php endif; ?>
    </div>
    <div style="display:flex; gap:8px; align-items:center;">
        <?php if ($nextLocked): ?>
            <?php
            $nextChapter = \Lms\ChapterService::getById((int) $nextLesson['chapter_id']);
            $nextWhen    = $nextChapter !== null
                ? DripService::unlockLabel(DripService::unlockAt($nextChapter, \Lms\EnrollmentService::dripAnchor($uid, $courseId)))
                : '';
            ?>
            <?php if (!$canManage && !$isAssessment): ?>
                <?php $offerNext = false; require __DIR__ . '/../includes/partials/lesson-completion-controls.php'; ?>
            <?php endif; ?>
            <span class="muted"><i class="bi bi-lock"></i> Next <?= e($nextWhen) ?></span>
        <?php elseif (!$canManage && !$isAssessment): ?>
            <?php $offerNext = true; require __DIR__ . '/../includes/partials/lesson-completion-controls.php'; ?>
        <?php elseif ($nav['next'] !== null): ?>
            <a class="btn" href="<?= e(lessonUrl($nav['next'], $previewQs)) ?>">
                Next <i class="bi bi-arrow-right"></i>
            </a>
        <?php else: ?>
            <a class="btn btn-secondary" href="/courses/view.php?c=<?= e($courseToken) ?><?= $previewQs ?>">
                Back to course
            </a>
        <?php endif; ?>
    </div>
</div>

<?php // Definitions for the terms linked above. ?>
<?php require __DIR__ . '/../includes/partials/glossary-modal.php'; ?>

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/lesson-highlight.js')) ?>"></script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
