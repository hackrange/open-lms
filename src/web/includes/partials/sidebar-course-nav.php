<?php
/**
 * Course lessons in the sidebar, for a learner who is inside a course.
 *
 * Author: Tim Rice
 *
 * Expects $navCourse (course row), set by the page before the header. Optional:
 *   $navLessonId  (int)    - the lesson being viewed, marked active
 *   $navPreviewQs (string) - "&preview=1" when a manager walks the course
 *
 * Shows unlocked chapters with their unfinished lessons, the current chapter
 * expanded, and a collapsed "Completed" list.
 *
 * No access check here: the caller ran CourseService::canViewContent() and
 * lessons/view.php re-checks every link.
 */

declare(strict_types=1);

use Lms\ChapterService;
use Lms\CourseService;
use Lms\DripService;
use Lms\GlossaryService;
use Lms\LessonService;

if (!defined('APP_ROOT') || !isset($navCourse) || !is_array($navCourse)) {
    return;
}

$navCourseId = (int) $navCourse['id'];
$navUid      = isset($uid) ? (int) $uid : 0;
if ($navUid === 0) {
    return;
}

/** Longest list rendered before linking to the outline. */
$navLimit = 25;

$navPreviewQs  = $navPreviewQs ?? '';
$navLessonId   = (int) ($navLessonId ?? 0);
$navCanManage  = CourseService::canManage($navUid, $navCourse);
// A manager in preview sees drip locks and progress like a learner.
$navAsManager  = $navCanManage && $navPreviewQs === '';

$navProgress   = $navAsManager ? [] : LessonService::progressForCourse($navUid, $navCourseId);
$navChapterLck = $navAsManager ? [] : DripService::chapterStatus($navUid, $navCourseId);

// Locked chapters are skipped entirely.
$navChapters = [];   // unlocked chapters, in course order
$navDone     = [];   // every completed lesson, in course order
$navHereId   = 0;    // the chapter to expand: the one being read
foreach (ChapterService::listByCourse($navCourseId) as $navChapter) {
    $navChapterId = (int) $navChapter['id'];
    $navLock      = $navChapterLck[$navChapterId] ?? null;
    if ($navLock !== null && !$navLock['unlocked']) {
        continue;
    }
    $navAll  = [];
    $navTodo = [];
    foreach (LessonService::listByChapter($navChapterId) as $navLesson) {
        if (!$navAsManager && $navLesson['status'] !== 'published') {
            continue;
        }
        $navEntry = [
            'id'      => (int) $navLesson['id'],
            'title'   => (string) $navLesson['title'],
            'chapter' => (string) $navChapter['title'],
            'url'     => lessonUrl($navLesson, $navPreviewQs),
            'done'    => ($navProgress[(int) $navLesson['id']] ?? '') === 'completed',
        ];
        if ((int) $navLesson['id'] === $navLessonId) {
            $navHereId = $navChapterId;
        }
        $navAll[] = $navEntry;
        if ($navEntry['done']) {
            $navDone[] = $navEntry;
        } else {
            $navTodo[] = $navEntry;
        }
    }
    if ($navAll !== []) {
        $navChapters[] = [
            'id'      => $navChapterId,
            'title'   => (string) $navChapter['title'],
            'all'     => $navAll,
            'lessons' => $navTodo,
        ];
    }
}

if ($navChapters === [] && $navDone === []) {
    return;
}

// No lesson open: expand the first chapter with work left.
if ($navHereId === 0) {
    foreach ($navChapters as $navGroup) {
        if ($navGroup['lessons'] !== []) {
            $navHereId = (int) $navGroup['id'];
            break;
        }
    }
}
// Everything finished: fall back to the last chapter.
if ($navHereId === 0 && $navChapters !== []) {
    $navHereId = (int) $navChapters[count($navChapters) - 1]['id'];
}

$navOutlineUrl = '/courses/view.php?c=' . CourseService::publicId($navCourse) . $navPreviewQs;

/**
 * Render one list of lessons, capped at $navLimit. $withChapter adds chapter
 * headings (used by the completed list).
 *
 * @param array<int, array{id:int,title:string,chapter:string,url:string}> $lessons
 */
$navLessonList = static function (array $lessons, bool $withChapter = false) use ($navLessonId, $navOutlineUrl, $navLimit): void {
    $shown       = array_slice($lessons, 0, $navLimit);
    $overflow    = count($lessons) - count($shown);
    $lastChapter = null;
    foreach ($shown as $item) {
        if ($withChapter && $item['chapter'] !== $lastChapter) {
            echo '<div class="nav-course-chapter"><span class="nav-label">' . e($item['chapter']) . '</span></div>';
            $lastChapter = $item['chapter'];
        }
        $active = $item['id'] === $navLessonId;
        $icon = $active ? 'bi-caret-right-fill' : (!empty($item['done']) ? 'bi-check-circle-fill' : 'bi-circle');
        echo '<a class="nav-link nav-sublink' . ($active ? ' active' : '')
           . (!empty($item['done']) ? ' is-done' : '') . '"'
           . ' href="' . e($item['url']) . '" title="' . e($item['title']) . '">'
           . '<i class="bi ' . $icon . '"></i>'
           . '<span class="nav-label">' . e($item['title']) . '</span></a>';
    }
    if ($overflow > 0) {
        echo '<a class="nav-link nav-sublink nav-course-more" href="' . e($navOutlineUrl) . '"'
           . ' title="See the full course outline">'
           . '<i class="bi bi-three-dots"></i><span class="nav-label">'
           . e($overflow . ' more in the outline') . '</span></a>';
    }
};
?>

<?php $sectionOpen('course', 'This Course'); ?>
    <a class="nav-link nav-course-title" href="<?= e($navOutlineUrl) ?>" title="<?= e((string) $navCourse['title']) ?>">
        <i class="bi bi-journal-text"></i><span class="nav-label"><?= e((string) $navCourse['title']) ?></span>
    </a>

    <?php foreach ($navChapters as $navGroup): ?>
        <?php
        // Open state is not persisted, so the current chapter always opens.
        $navHere = (int) $navGroup['id'] === $navHereId;
        // The open chapter lists every lesson; the others only what is left.
        $navItems = $navHere ? $navGroup['all'] : $navGroup['lessons'];
        if ($navItems === []) {
            continue;
        }
        $navLeft = count($navGroup['lessons']);
        ?>
        <div class="nav-expand-item nav-course-group<?= $navHere ? ' active' : '' ?>"
             data-nav-expand="course-chapter-<?= e((string) $navGroup['id']) ?>"
             data-nav-expand-default="<?= $navHere ? '1' : '0' ?>"
             data-nav-expand-persist="0">
            <button type="button" class="nav-expand-toggle" aria-expanded="<?= $navHere ? 'true' : 'false' ?>"
                    title="<?= e($navGroup['title']) ?>">
                <i class="bi <?= $navHere ? 'bi-folder2-open' : 'bi-folder2' ?>"></i>
                <span class="nav-label"><?= e($navGroup['title']) ?></span>
                <span class="nav-count nav-label" title="<?= $navLeft > 0 ? e($navLeft . ' still to do') : 'Chapter complete' ?>">
                    <?= $navLeft > 0 ? e((string) $navLeft) : '<i class="bi bi-check2"></i>' ?>
                </span>
                <i class="bi bi-chevron-down nav-expand-caret" aria-hidden="true"></i>
            </button>
            <div class="nav-sub">
                <?php $navLessonList($navItems); ?>
            </div>
        </div>
    <?php endforeach; ?>

    <?php if ($navChapters === [] && !$navAsManager): ?>
        <div class="nav-course-chapter"><span class="nav-label">Nothing left to do here</span></div>
    <?php endif; ?>

    <?php if (GlossaryService::countForCourse($navCourseId) > 0): ?>
        <a class="nav-link nav-sublink" href="/courses/glossary.php?c=<?= e(CourseService::publicId($navCourse)) ?>"
           title="Glossary">
            <i class="bi bi-book"></i><span class="nav-label">Glossary</span>
        </a>
    <?php endif; ?>

    <?php if ($navDone !== []): ?>
        <?php // Starts collapsed; the learner's choice
              // is remembered. ?>
        <div class="nav-expand-item" data-nav-expand="course-completed" data-nav-expand-default="0">
            <button type="button" class="nav-expand-toggle" aria-expanded="false" title="Completed lessons">
                <i class="bi bi-check2-circle"></i>
                <span class="nav-label">Completed</span>
                <span class="nav-count nav-label"><?= e((string) count($navDone)) ?></span>
                <i class="bi bi-chevron-down nav-expand-caret" aria-hidden="true"></i>
            </button>
            <div class="nav-sub">
                <?php $navLessonList($navDone, true); ?>
            </div>
        </div>
    <?php endif; ?>
<?php $sectionClose(); ?>
