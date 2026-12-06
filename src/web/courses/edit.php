<?php
/**
 * Course editor: metadata, cover image, chapters, and lessons.
 *
 * Author: Tim Rice
 *
 * Every mutation re-checks that the chapter or lesson belongs to this course.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\ChapterService;
use Lms\LessonService;
use Lms\MediaService;
use Lms\AssessmentService;
use Lms\CertificateService;
use Lms\AuditLog;

/** Assessment lesson types whose learner answers can be reset. */
const RESETTABLE_ASSESSMENT_TYPES = ['quiz', 'exam', 'survey', 'assignment'];

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque public id, not the sequential course id.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to edit this course.');
}
$courseId    = (int) $course['id'];
$courseToken = CourseService::publicId($course);

$ownsChapter = static function (int $chapterId) use ($courseId): bool {
    $c = ChapterService::getById($chapterId);
    return $c !== null && (int) $c['course_id'] === $courseId;
};
$ownsLesson = static function (int $lessonId) use ($courseId): bool {
    $l = LessonService::getById($lessonId);
    return $l !== null && (int) $l['course_id'] === $courseId;
};

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    // Drag-reorder posts repeat from one page, so the token is checked but
    // not consumed. The UPDATEs are scoped to this course/chapter.
    if ($action === 'reorder_chapters' || $action === 'reorder_lessons') {
        Security::requireCsrf(false);
        $ids = array_values(array_filter(
            array_map('intval', explode(',', (string) ($_POST['order'] ?? ''))),
            static fn ($v) => $v > 0
        ));
        if ($action === 'reorder_chapters') {
            ChapterService::reorder($courseId, $ids);
        } elseif ($ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
            LessonService::reorder((int) $_POST['chapter_id'], $ids);
        }
        http_response_code(204);
        exit;
    }

    Security::requireCsrf();

    if ($action === 'update_course') {
        $str = static fn (string $key, string $default = ''): string
            => is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
        $fields = [
            'title'             => trim($str('title', (string) $course['title'])),
            'summary'           => trim($str('summary')),
            'description'       => $str('description'),
            'status'             => (string) ($_POST['status'] ?? 'draft'),
            'visibility'         => (string) ($_POST['visibility'] ?? 'restricted'),
            'issues_certificate' => $_POST['issues_certificate'] ?? null,
            'certificate_hours'  => $_POST['certificate_hours'] ?? null,
            'require_assessment_pass' => $_POST['require_assessment_pass'] ?? null,
            'allow_self_enroll'  => $_POST['allow_self_enroll'] ?? null,
            'allow_access_request' => $_POST['allow_access_request'] ?? null,
            'enrollment_open'    => $_POST['enrollment_open'] ?? null,
            'enrollment_closed_message' => $str('enrollment_closed_message'),
        ];
        $error = (string) CourseService::fieldsError($fields);
        if ($error === '') {
            CourseService::update($uid, $courseId, $fields);
            redirect('/courses/edit.php?c=' . $courseToken);
        }
    }

    if ($action === 'upload_cover' && !empty($_FILES['cover']['name'])) {
        $result = MediaService::upload($uid, $_FILES['cover'], null, ['image']);
        if ($result['status'] === 'ok') {
            CourseService::setCover($courseId, $result['id']);
            redirect('/courses/edit.php?c=' . $courseToken);
        }
        $error = 'The cover was not changed. Upload a PNG, JPEG, GIF or WebP image. ' . $result['message'];
    }

    if ($action === 'add_chapter') {
        $title = is_string($_POST['chapter_title'] ?? null) ? trim($_POST['chapter_title']) : '';
        $error = (string) ChapterService::titleError($title);
        if ($error === '') {
            ChapterService::create($courseId, $title);
            redirect('/courses/edit.php?c=' . $courseToken);
        }
    }

    if ($action === 'rename_chapter' && $ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
        $title = is_string($_POST['chapter_title'] ?? null) ? trim($_POST['chapter_title']) : '';
        $error = (string) ChapterService::titleError($title);
        if ($error === '') {
            ChapterService::rename((int) $_POST['chapter_id'], $title);
            redirect('/courses/edit.php?c=' . $courseToken);
        }
    }

    if ($action === 'delete_chapter' && $ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
        ChapterService::delete((int) $_POST['chapter_id']);
        redirect('/courses/edit.php?c=' . $courseToken);
    }

    if ($action === 'duplicate_chapter' && $ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
        ChapterService::duplicate((int) $_POST['chapter_id']);
        redirect('/courses/edit.php?c=' . $courseToken);
    }

    if ($action === 'set_chapter_drip' && $ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
        $days  = is_string($_POST['drip_days'] ?? null) && trim($_POST['drip_days']) !== '' ? trim($_POST['drip_days']) : '0';
        $error = (string) ChapterService::dripError($days);
        if ($error === '') {
            ChapterService::setDrip((int) $_POST['chapter_id'], (int) $days);
            redirect('/courses/edit.php?c=' . $courseToken);
        }
    }

    if ($action === 'add_lesson' && $ownsChapter((int) ($_POST['chapter_id'] ?? 0))) {
        $title = is_string($_POST['lesson_title'] ?? null) ? trim($_POST['lesson_title']) : '';
        $type  = (string) ($_POST['lesson_type'] ?? '');
        if ($title === '' || !isset(LessonService::TYPES[$type])) {
            $error = 'Enter a lesson title and choose a type.';
        } else {
            $error = (string) LessonService::titleError($title);
        }
        if ($error === '') {
            $lessonId = LessonService::create($courseId, (int) $_POST['chapter_id'], $title, $type);
            redirect('/lessons/edit.php?c=' . LessonService::publicId($lessonId));
        }
    }

    if ($action === 'delete_lesson' && $ownsLesson((int) ($_POST['lesson_id'] ?? 0))) {
        LessonService::delete((int) $_POST['lesson_id']);
        redirect('/courses/edit.php?c=' . $courseToken);
    }

    if ($action === 'duplicate_lesson' && $ownsLesson((int) ($_POST['lesson_id'] ?? 0))) {
        LessonService::duplicate((int) $_POST['lesson_id']);
        redirect('/courses/edit.php?c=' . $courseToken);
    }

    // Reset every learner's answers and scores for one assessment here.
    if ($action === 'reset_assessment' && $ownsLesson((int) ($_POST['lesson_id'] ?? 0))) {
        $target = LessonService::getById((int) $_POST['lesson_id']);
        if ($target !== null
            && in_array((string) $target['lesson_type'], RESETTABLE_ASSESSMENT_TYPES, true)) {
            $reset = AssessmentService::resetForLesson((int) $target['id']);
            // A cleared completion can invalidate a certificate: re-evaluate
            // each affected learner.
            foreach ($reset['user_ids'] as $learnerId) {
                CertificateService::revokeIfIncomplete($learnerId, $course);
            }
            AuditLog::record('assessment_reset', $uid, 'lesson', (int) $target['id']);
        }
        redirect('/courses/edit.php?c=' . $courseToken);
    }
}

$course   = CourseService::getById($courseId); // refresh after edits
$chapters = ChapterService::listByCourse($courseId);

$pageTitle   = 'Edit: ' . $course['title'];
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>

<p>
    <a class="btn btn-secondary" href="/courses/people.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-people"></i> Students and instructors
    </a>
    <a class="btn btn-secondary" href="/courses/glossary-edit.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-book"></i> Glossary
        <?php $glossaryCount = \Lms\GlossaryService::countForCourse($courseId); ?>
        <?php if ($glossaryCount > 0): ?>(<?= e((string) $glossaryCount) ?>)<?php endif; ?>
    </a>
    <a class="btn btn-secondary" href="/courses/view.php?c=<?= e(CourseService::publicId($courseId)) ?>&preview=1">
        <i class="bi bi-eye"></i> Preview as learner
    </a>
</p>

<!-- Course metadata -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-sliders"></i> Course details</h3>
    <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_course">
        <div class="form-group">
            <label for="title">Title</label>
            <input class="form-control" type="text" id="title" name="title" value="<?= e($course['title']) ?>" required>
        </div>
        <div class="form-group">
            <label for="summary">Summary</label>
            <input class="form-control" type="text" id="summary" name="summary" maxlength="500"
                   value="<?= e($course['summary'] ?? '') ?>">
        </div>
        <div class="form-group">
            <label for="description">Description</label>
            <textarea class="form-control" id="description" name="description" rows="4"><?= e($course['description'] ?? '') ?></textarea>
        </div>
        <div class="form-group">
            <label for="status">Status</label>
            <select class="form-control" id="status" name="status">
                <?php $mayPublish = CourseService::canPublish($uid); ?>
                <?php foreach (['draft', 'published', 'archived'] as $st): ?>
                    <option value="<?= e($st) ?>" <?= $course['status'] === $st ? 'selected' : '' ?>
                        <?= ($st === 'published' && !$mayPublish && $course['status'] !== 'published') ? 'disabled' : '' ?>><?= e(ucfirst($st)) ?></option>
                <?php endforeach; ?>
            </select>
            <small class="muted">Only published courses are visible to learners.<?php if (!$mayPublish): ?>
                An administrator publishes the course. When it is ready, ask an administrator to review it.<?php endif; ?></small>
        </div>
        <div class="form-group">
            <label for="visibility">Who can access</label>
            <?php $vis = $course['visibility'] ?? 'restricted'; ?>
            <select class="form-control" id="visibility" name="visibility">
                <option value="restricted" <?= $vis === 'restricted' ? 'selected' : '' ?>>Restricted to enrolled users and assigned groups</option>
                <option value="all_users" <?= $vis === 'all_users' ? 'selected' : '' ?>>Available to all signed-in users</option>
            </select>
            <small class="muted">Publishing controls whether a course is live; this controls who may open it.</small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="allow_self_enroll" value="1" <?= (int) $course['allow_self_enroll'] === 1 ? 'checked' : '' ?>>
                Allow students to self-enroll from the catalog
            </label>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="allow_access_request" value="1" <?= (int) ($course['allow_access_request'] ?? 0) === 1 ? 'checked' : '' ?>>
                Let students request access with an application form
            </label>
            <small class="muted">For an invitation-only course: a student who is not enrolled can submit a short
                application, and the reviewers are emailed the answers. Ignored when self-enrollment is on.
                <a href="/courses/access-form.php?c=<?= e($courseToken) ?>">Edit the application form</a></small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="enrollment_open" value="1" <?= CourseService::enrollmentOpen($course) ? 'checked' : '' ?>>
                Open enrollment
            </label>
            <small class="muted">Clear this when the course is full. It stays in the catalog with its
                description, but anyone who is not already enrolled sees the message below instead of the
                enroll button or the application form. People already enrolled are not affected.</small>
            <?php $eaWaiting = \Lms\EnrollmentAlertService::countFor($courseId); ?>
            <?php if ($eaWaiting > 0): ?>
                <small class="muted" style="display:block; margin-top:4px;"><i class="bi bi-bell"></i>
                    <strong><?= e((string) $eaWaiting) ?></strong>
                    <?= $eaWaiting === 1 ? 'person is' : 'people are' ?> waiting to hear when this reopens.
                    They are emailed once, as soon as you tick this box and save.</small>
            <?php endif; ?>
        </div>
        <div class="form-group">
            <label for="enrollment_closed_message">Message when enrollment is closed</label>
            <textarea class="form-control" id="enrollment_closed_message" name="enrollment_closed_message"
                      rows="2" placeholder="<?= e(CourseService::ENROLLMENT_CLOSED_DEFAULT) ?>"><?= e((string) ($course['enrollment_closed_message'] ?? '')) ?></textarea>
            <small class="muted">Leave blank to use the default wording shown above.</small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="issues_certificate" value="1" <?= (int) ($course['issues_certificate'] ?? 1) === 1 ? 'checked' : '' ?>>
                Award a completion certificate when a learner finishes every lesson
            </label>
            <label for="certificate_hours" style="display:block; margin-top:10px;">Credit hours</label>
            <input class="form-control" type="number" id="certificate_hours" name="certificate_hours"
                   min="0" max="99999" step="0.5" style="width:120px;"
                   value="<?= e(CourseService::formatHours($course['certificate_hours'] ?? null) ?? '') ?>">
            <small class="muted">Printed on the certificate, for example "8 hours of instruction".
                Leave blank to keep hours off the certificate.</small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="require_assessment_pass" value="1" <?= (int) ($course['require_assessment_pass'] ?? 0) === 1 ? 'checked' : '' ?>>
                Require passing the course's quiz/exam before the course is complete
            </label>
        </div>
        <button class="btn" type="submit">Save details</button>
    </form>
</div>

<!-- Cover image -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-image"></i> Cover image</h3>
    <?php if (!empty($course['cover_media_id'])): ?>
        <p><img src="<?= e(mediaUrl((int) $course['cover_media_id'])) ?>" alt="cover"
                style="max-width:280px; border-radius:var(--radius);"></p>
    <?php endif; ?>
    <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="upload_cover">
        <div class="form-group">
            <input class="form-control" type="file" name="cover" accept="image/*" required>
        </div>
        <button class="btn" type="submit">Upload cover</button>
    </form>
</div>

<?php if (\Lms\TeamsService::isEnabled()): ?>
    <?php $tChan = \Lms\TeamsService::channelFor((int) $course['id']); ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-microsoft-teams"></i> Discussion channel</h3>
        <?php if ($tChan === null): ?>
            <p class="muted">Create a Microsoft Teams channel so learners can chat about this course from the course page or in Teams.</p>
            <form method="post" action="/courses/teams-post.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_channel">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <input type="hidden" name="return" value="/courses/edit.php?c=<?= e($courseToken) ?>">
                <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Create discussion channel</button>
            </form>
        <?php else: ?>
            <p class="muted">This course has a discussion channel. Learners see it on the course page; you can also open it in Teams.</p>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php if (!empty($tChan['web_url'])): ?>
                    <a class="btn btn-secondary" href="<?= e((string) $tChan['web_url']) ?>" target="_blank" rel="noopener noreferrer">
                        <i class="bi bi-box-arrow-up-right"></i> Open in Teams</a>
                <?php endif; ?>
                <form method="post" action="/courses/teams-post.php"
                      data-confirm="Unlink this course from its Teams channel? The channel itself is not deleted."
                      data-confirm-title="Reset channel link" data-confirm-button="Reset">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reset_channel">
                    <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                    <input type="hidden" name="return" value="/courses/edit.php?c=<?= e($courseToken) ?>">
                    <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Reset channel link</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- Chapters and lessons -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-list-ol"></i> Add a chapter</h3>
    <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_chapter">
        <div class="form-group">
            <input class="form-control" type="text" name="chapter_title" placeholder="Chapter title" required>
        </div>
        <button class="btn" type="submit">Add chapter</button>
    </form>
</div>

<p class="muted" style="font-size:0.85rem;"><i class="bi bi-grip-vertical"></i> Drag the handles to reorder chapters and lessons. Changes save automatically.</p>

<div id="chapter-list" data-course="<?= e($courseToken) ?>" data-csrf="<?= e(csrfToken()) ?>">
<?php foreach ($chapters as $chapter): ?>
    <div class="card chapter-card" style="margin-bottom:16px;" data-chapter-id="<?= e((string) $chapter['id']) ?>">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
            <h3 style="margin:0; display:flex; align-items:center; gap:8px; flex:1;">
                <span class="drag-handle chapter-handle" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>
                <!-- Editable in place: type a new title and press Enter, or use the tick. -->
                <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
                      style="display:flex; align-items:center; gap:6px; flex:1; margin:0;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="rename_chapter">
                    <input type="hidden" name="chapter_id" value="<?= e((string) $chapter['id']) ?>">
                    <input class="form-control chapter-title-input" type="text" name="chapter_title"
                           value="<?= e($chapter['title']) ?>" required aria-label="Chapter title"
                           style="font-size:1.05rem; font-weight:600; padding:4px 8px; max-width:520px;">
                    <button class="btn btn-secondary" type="submit" title="Rename chapter"><i class="bi bi-check-lg"></i></button>
                </form>
            </h3>
            <div style="display:flex; gap:6px;">
                <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="duplicate_chapter">
                    <input type="hidden" name="chapter_id" value="<?= e((string) $chapter['id']) ?>">
                    <button class="btn btn-secondary" type="submit" title="Duplicate chapter"><i class="bi bi-files"></i></button>
                </form>
                <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
                      data-confirm="Delete this chapter and its lessons?" data-confirm-danger>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_chapter">
                    <input type="hidden" name="chapter_id" value="<?= e((string) $chapter['id']) ?>">
                    <button class="btn btn-secondary" type="submit" title="Delete chapter"><i class="bi bi-trash"></i></button>
                </form>
            </div>
        </div>

        <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
              style="display:flex; align-items:center; gap:8px; margin:10px 0; font-size:0.85rem;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_chapter_drip">
            <input type="hidden" name="chapter_id" value="<?= e((string) $chapter['id']) ?>">
            <i class="bi bi-clock-history" title="Drip release"></i>
            <label style="margin:0;">Unlock
                <input type="number" name="drip_days" min="0" max="3650" style="width:70px;"
                       value="<?= e((string) (int) ($chapter['drip_days'] ?? 0)) ?>">
                days after enrollment</label>
            <button class="btn btn-secondary" type="submit">Save</button>
            <?php if ((int) ($chapter['drip_days'] ?? 0) === 0): ?>
                <span class="muted">(opens on day one: at enrollment, or on the class start date for a cohort)</span>
            <?php endif; ?>
        </form>

        <?php $lessons = LessonService::listByChapter((int) $chapter['id']); ?>
        <ul class="lesson-list" style="list-style:none; padding:0;" data-chapter-id="<?= e((string) $chapter['id']) ?>">
            <?php foreach ($lessons as $lesson): ?>
                <li style="display:flex; justify-content:space-between; align-items:center; padding:6px 0; border-bottom:1px solid #eee;"
                    data-lesson-id="<?= e((string) $lesson['id']) ?>">
                    <span style="display:flex; align-items:center; gap:8px;">
                        <span class="drag-handle lesson-handle" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>
                        <span>
                            <a href="/lessons/edit.php?c=<?= e(LessonService::publicId($lesson)) ?>"><?= e($lesson['title']) ?></a>
                            <span class="muted" style="font-size:0.8rem;">
                                (<?= e(LessonService::TYPES[$lesson['lesson_type']] ?? $lesson['lesson_type']) ?>,
                                <?= e($lesson['status']) ?>)
                            </span>
                        </span>
                    </span>
                    <div style="display:flex; gap:6px;">
                        <?php if (in_array($lesson['lesson_type'], RESETTABLE_ASSESSMENT_TYPES, true)): ?>
                            <a class="btn btn-secondary" href="/lessons/gradebook.php?c=<?= e(LessonService::publicId($lesson)) ?>"
                               title="Gradebook"><i class="bi bi-table"></i></a>
                            <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
                                  data-confirm="Reset every learner’s answers and scores for &quot;<?= e($lesson['title']) ?>&quot;? This deletes all attempts and cannot be undone." data-confirm-danger>
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reset_assessment">
                                <input type="hidden" name="lesson_id" value="<?= e((string) $lesson['id']) ?>">
                                <button class="btn btn-secondary" type="submit" title="Reset all answers and scores"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="duplicate_lesson">
                            <input type="hidden" name="lesson_id" value="<?= e((string) $lesson['id']) ?>">
                            <button class="btn btn-secondary" type="submit" title="Duplicate lesson"><i class="bi bi-files"></i></button>
                        </form>
                        <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
                              data-confirm="Delete this lesson?" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_lesson">
                            <input type="hidden" name="lesson_id" value="<?= e((string) $lesson['id']) ?>">
                            <button class="btn btn-secondary" type="submit" title="Delete lesson"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

        <form method="post" action="/courses/edit.php?c=<?= e($courseToken) ?>"
              style="display:flex; gap:8px; flex-wrap:wrap; align-items:end;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="add_lesson">
            <input type="hidden" name="chapter_id" value="<?= e((string) $chapter['id']) ?>">
            <div class="form-group" style="flex:1; margin:0;">
                <input class="form-control" type="text" name="lesson_title" placeholder="New lesson title" required>
            </div>
            <div class="form-group" style="margin:0;">
                <select class="form-control" name="lesson_type">
                    <?php foreach (LessonService::TYPES as $key => $label): ?>
                        <?php $soon = !in_array($key, LessonService::AVAILABLE_TYPES, true); ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?><?= $soon ? ' (coming soon)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Add lesson</button>
        </form>
    </div>
<?php endforeach; ?>
</div><!-- /#chapter-list -->

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/authoring.js')) ?>"></script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
