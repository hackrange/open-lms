<?php
/**
 * Course detail. Shows the lesson outline to enrolled users and managers;
 * offers enrollment to everyone else for a published course.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\ChapterService;
use Lms\LessonService;
use Lms\EnrollmentService;
use Lms\CertificateService;
use Lms\DripService;
use Lms\TeamsService;
use Lms\GraphService;
use Lms\HtmlSanitizer;
use Lms\AccessRequestService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque public id, not the sequential course id.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null) {
    http_response_code(404);
    exit('Course not found.');
}

$canManage = CourseService::canManage($uid, $course);
$canView   = CourseService::canViewContent($uid, $course);

// Manager preview of the learner view. Changes rendering only, not access.
$previewing = $canManage && !empty($_GET['preview']);
$asManager  = $canManage && !$previewing;
$previewQs  = $previewing ? '&preview=1' : '';

// A non-enrolled user sees a published course's landing page only, and not
// even that while an instructor is viewing as a student.
if (!$canView && ($course['status'] !== 'published' || \Lms\Impersonation::isReadOnly())) {
    http_response_code(403);
    exit('You do not have access to this course.');
}

$pageTitle   = $course['title'];
$currentPage = '';
// Sidebar: the lessons this learner still has to work on.
if ($canView) {
    $navCourse    = $course;
    $navPreviewQs = $previewQs;
}
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($previewing): ?>
    <div class="alert alert-info" style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
        <span><i class="bi bi-eye"></i> Previewing as a learner. Progress is not recorded.</span>
        <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e(CourseService::publicId($course)) ?>">Exit preview</a>
    </div>
<?php endif; ?>

<p class="muted"><?= e($course['summary'] ?? '') ?></p>

<?php if (!$canView): ?>
    <?php if (!CourseService::enrollmentOpen($course)): ?>
        <?php // The course itself stays readable above; only the way in is put away. ?>
        <div class="alert alert-info">
            <i class="bi bi-hourglass-split"></i> <?= nl2br(e(CourseService::enrollmentClosedMessage($course))) ?>
        </div>
        <?php
        $eaReturn = '/courses/view.php?c=' . CourseService::publicId($course);
        require __DIR__ . '/../includes/partials/enrollment-alert-button.php';
        ?>
    <?php elseif ((int) $course['allow_self_enroll'] === 1): ?>
        <div class="alert alert-info">Enroll to access this course's lessons.</div>
        <form method="post" action="/courses/catalog.php">
            <?= csrfField() ?>
            <input type="hidden" name="course_token" value="<?= e(CourseService::publicId($course)) ?>">
            <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Enroll now</button>
        </form>
    <?php elseif (AccessRequestService::openFor($course)): ?>
        <?php $request = AccessRequestService::forUser($uid, (int) $course['id']); ?>
        <?php if ($request !== null && $request['status'] === 'pending'): ?>
            <div class="alert alert-info">
                <i class="bi bi-hourglass-split"></i> We are reviewing your application. We will email you once
                a decision has been made.
            </div>
        <?php else: ?>
            <div class="alert alert-info">
                <i class="bi bi-lock"></i> This course is by invitation. Tell us about yourself and we will
                review your application.
            </div>
            <p><a class="btn" href="/courses/request-access.php?c=<?= e(CourseService::publicId($course)) ?>">
                <i class="bi bi-envelope-paper"></i> Request access</a></p>
        <?php endif; ?>
    <?php else: ?>
        <div class="alert alert-info">Enroll to access this course's lessons.</div>
        <p class="muted"><i class="bi bi-lock"></i> Enrollment is by invitation.</p>
    <?php endif; ?>
<?php else: ?>
    <?php
    // Course-level actions share one row: Edit course, Glossary, Discussion.
    $hasGlossary   = \Lms\GlossaryService::countForCourse((int) $course['id']) > 0;
    $hasDiscussion = TeamsService::isEnabled() && TeamsService::channelFor((int) $course['id']) !== null;
    ?>
    <?php if ($asManager || $hasGlossary || $hasDiscussion): ?>
        <div class="course-actions">
            <?php if ($asManager): ?>
                <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e(CourseService::publicId($course)) ?>">
                    <i class="bi bi-pencil"></i> Edit course</a>
            <?php endif; ?>
            <?php if ($hasGlossary): ?>
                <a class="btn btn-secondary" href="/courses/glossary.php?c=<?= e(CourseService::publicId($course)) ?>">
                    <i class="bi bi-book"></i> Glossary</a>
            <?php endif; ?>
            <?php if ($hasDiscussion): ?>
                <a class="btn btn-secondary" href="#discussion" id="discussionLink">
                    <i class="bi bi-chat-dots"></i> Discussion
                    <span id="teamsUnread" style="display:none; background:var(--brand); color:#fff; border-radius:10px; padding:0 7px; font-size:0.75rem; margin-left:4px;">0</span>
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($_GET['completed'])): ?>
        <?php if ((int) (\Lms\LessonService::courseProgress($uid, (int) $course['id'])['percent'] ?? 0) >= 100): ?>
            <div class="alert alert-success"><i class="bi bi-trophy"></i> You have completed this course. Well done!</div>
        <?php else: ?>
            <div class="alert alert-info"><i class="bi bi-check2-circle"></i> You have finished everything that is open to you so far. The rest of the course is listed below.</div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!empty($course['description'])): ?>
        <div class="card" style="margin-bottom:18px;"><?= nl2br(e($course['description'])) ?></div>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/partials/course-search-box.php'; ?>

    <?php
    $progress   = LessonService::progressForCourse($uid, (int) $course['id']);
    $chapters   = ChapterService::listByCourse((int) $course['id']);
    $courseProg = LessonService::courseProgress($uid, (int) $course['id']);
    $resumeId   = $asManager ? null : DripService::firstAvailableIncomplete($uid, (int) $course['id']);
    // Drip lock per chapter; managers and preview see everything.
    $chapterLock = $asManager ? [] : DripService::chapterStatus($uid, (int) $course['id']);
    ?>

    <?php
    // Record completion if the learner has finished everything.
    $completion = null;
    if (!$canManage && $courseProg['total'] > 0 && $courseProg['percent'] >= 100) {
        $completion = CertificateService::recordIfComplete($uid, $course);
    }
    ?>

    <?php if (!$asManager && $courseProg['total'] > 0): ?>
        <div class="card" style="margin-bottom:18px;">
            <div style="display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap;">
                <div style="flex:1; min-width:200px;">
                    <div style="display:flex; justify-content:space-between; margin-bottom:6px;">
                        <strong>Your progress</strong>
                        <span class="muted"><?= e((string) $courseProg['completed']) ?> / <?= e((string) $courseProg['total']) ?> lessons (<?= e((string) $courseProg['percent']) ?>%)</span>
                    </div>
                    <div class="progress-bar"><div class="progress-fill" style="width:<?= e((string) $courseProg['percent']) ?>%;"></div></div>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <?php if (CertificateService::available($uid, $course)): ?>
                        <a class="btn" href="/courses/certificate.php?c=<?= e(CourseService::publicId($course)) ?>">
                            <i class="bi bi-award"></i> Certificate
                        </a>
                        <?php
                        $shareCourse     = $course;
                        $shareCompletion = CertificateService::getCompletion($uid, (int) $course['id']) ?? [];
                        require __DIR__ . '/../includes/partials/certificate-share.php';
                        ?>
                    <?php elseif ($resumeId !== null): ?>
                        <a class="btn" href="<?= e(lessonUrl($resumeId, $previewQs)) ?>">
                            <i class="bi bi-play-fill"></i>
                            <?= $courseProg['completed'] > 0 ? 'Resume' : 'Start course' ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($chapters === []): ?>
        <div class="alert alert-info">No lessons have been added yet.</div>
    <?php else: ?>
        <div id="lessonFilters" style="display:flex; gap:8px; margin-bottom:14px; flex-wrap:wrap;">
            <button type="button" class="btn" data-filter="all">Show all</button>
            <button type="button" class="btn btn-secondary" data-filter="completed">Show completed</button>
            <button type="button" class="btn btn-secondary" data-filter="incomplete">Hide completed</button>
        </div>
        <p class="muted" id="lessonFilterEmpty" style="display:none;">No lessons match this filter.</p>
        <?php foreach ($chapters as $chapter): ?>
            <?php
            $lockState   = $chapterLock[(int) $chapter['id']] ?? null;
            $locked      = $lockState !== null && !$lockState['unlocked'];
            // An opening date, or a note that the instructor is holding it.
            $unlockLabel = DripService::lockedLabel($lockState);

            // Students see published lessons only.
            $lessons = LessonService::listByChapter((int) $chapter['id']);
            $visible = array_values(array_filter(
                $lessons,
                static fn (array $l): bool => $asManager || $l['status'] === 'published'
            ));

            // Complete when every visible lesson is. Completed chapters start
            // collapsed.
            $chapterComplete = $visible !== [];
            foreach ($visible as $l) {
                if (($progress[(int) $l['id']] ?? '') !== 'completed') {
                    $chapterComplete = false;
                    break;
                }
            }
            ?>
            <details class="card chapter-card" style="margin-bottom:16px;" <?= $chapterComplete ? '' : 'open' ?>>
                <summary style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:1.05rem; font-weight:600;">
                    <?php if ($locked): ?><i class="bi bi-lock-fill" style="color:var(--muted);"></i><?php endif; ?>
                    <?= e($chapter['title']) ?>
                    <?php if ($chapterComplete): ?>
                        <span class="muted" style="font-size:0.85rem; font-weight:normal;">
                            <i class="bi bi-check2-circle" style="color:var(--success);"></i> (Completed)
                        </span>
                    <?php endif; ?>
                    <?php if ($locked): ?>
                        <span class="muted" style="font-size:0.8rem; font-weight:normal;"><?= e($unlockLabel) ?></span>
                    <?php endif; ?>
                </summary>
                <?php if ($visible === []): ?>
                    <p class="muted" style="margin-top:10px;">No lessons in this chapter yet.</p>
                <?php else: ?>
                    <ul style="list-style:none; padding:0; margin:10px 0 0;">
                        <?php foreach ($visible as $lesson): ?>
                            <?php
                            $done = ($progress[(int) $lesson['id']] ?? '') === 'completed';
                            $icon = $done ? 'bi-check-circle-fill' : 'bi-circle';
                            ?>
                            <li class="lesson-item" data-complete="<?= $done ? '1' : '0' ?>" style="padding:8px 0; border-bottom:1px solid #eee;">
                                <?php if ($locked): ?>
                                    <span class="muted">
                                        <i class="bi bi-lock"></i> <?= e($lesson['title']) ?>
                                    </span>
                                <?php else: ?>
                                    <a href="<?= e(lessonUrl($lesson, $previewQs)) ?>">
                                        <i class="bi <?= e($icon) ?>" style="color:<?= $done ? 'var(--success)' : 'var(--muted)' ?>;"></i>
                                        <?= e($lesson['title']) ?>
                                    </a>
                                <?php endif; ?>
                                <span class="muted" style="font-size:0.8rem;">
                                    (<?= e(LessonService::TYPES[$lesson['lesson_type']] ?? $lesson['lesson_type']) ?>)
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php require __DIR__ . '/../includes/partials/teams-discussion.php'; ?>
<?php endif; ?>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var bar = document.getElementById('lessonFilters');
    if (!bar) { return; }
    var STORAGE_KEY = 'lms.lessonFilter';
    var buttons  = bar.querySelectorAll('button[data-filter]');
    var lessons  = document.querySelectorAll('.lesson-item');
    var chapters = document.querySelectorAll('.chapter-card');
    var emptyMsg = document.getElementById('lessonFilterEmpty');

    // Remember each chapter's default state so "Show all" can restore it.
    Array.prototype.forEach.call(chapters, function (ch) {
        ch.dataset.defaultOpen = ch.hasAttribute('open') ? '1' : '0';
    });

    function matches(li, filter) {
        var done = li.getAttribute('data-complete') === '1';
        if (filter === 'completed') { return done; }
        if (filter === 'incomplete') { return !done; }
        return true; // all
    }

    function apply(filter) {
        var anyVisible = false;
        Array.prototype.forEach.call(lessons, function (li) {
            li.style.display = matches(li, filter) ? '' : 'none';
        });
        Array.prototype.forEach.call(chapters, function (ch) {
            var shown = ch.querySelectorAll('.lesson-item').length &&
                Array.prototype.some.call(ch.querySelectorAll('.lesson-item'), function (li) {
                    return li.style.display !== 'none';
                });
            ch.style.display = shown ? '' : 'none';
            if (shown) {
                anyVisible = true;
                // Filtering forces chapters open so matches are visible.
                if (filter === 'all') {
                    if (ch.dataset.defaultOpen === '1') { ch.setAttribute('open', ''); }
                    else { ch.removeAttribute('open'); }
                } else {
                    ch.setAttribute('open', '');
                }
            }
        });
        if (emptyMsg) { emptyMsg.style.display = anyVisible ? 'none' : ''; }
        Array.prototype.forEach.call(buttons, function (b) {
            var active = b.getAttribute('data-filter') === filter;
            b.className = 'btn' + (active ? '' : ' btn-secondary');
        });
    }

    var saved = 'all';
    try { saved = localStorage.getItem(STORAGE_KEY) || 'all'; } catch (e) { /* private mode */ }
    if (['all', 'completed', 'incomplete'].indexOf(saved) === -1) { saved = 'all'; }
    apply(saved);

    Array.prototype.forEach.call(buttons, function (b) {
        b.addEventListener('click', function () {
            var filter = b.getAttribute('data-filter');
            try { localStorage.setItem(STORAGE_KEY, filter); } catch (e) { /* private mode */ }
            apply(filter);
        });
    });
})();
</script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
