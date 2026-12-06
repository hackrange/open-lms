<?php
/**
 * Gradebook index: the assessments in every course the user manages, each
 * linking to its gradebook.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\ChapterService;
use Lms\LessonService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!Acl::hasPermission($uid, 'course.edit') && !Acl::hasPermission($uid, 'course.create')) {
    http_response_code(403);
    exit('You do not have permission to view gradebooks.');
}

$assessmentTypes = ['quiz', 'exam', 'survey', 'assignment', 'rhel_exam'];

$courses = CourseService::listManageable($uid);
$byCourse = [];
foreach ($courses as $course) {
    $items = [];
    foreach (ChapterService::listByCourse((int) $course['id']) as $chapter) {
        foreach (LessonService::listByChapter((int) $chapter['id']) as $lesson) {
            if (in_array((string) $lesson['lesson_type'], $assessmentTypes, true)) {
                $items[] = ['lesson' => $lesson, 'chapter' => $chapter['title']];
            }
        }
    }
    if ($items !== []) {
        $byCourse[] = ['course' => $course, 'items' => $items];
    }
}

$pageTitle   = 'Gradebooks';
$currentPage = 'gradebooks';
require __DIR__ . '/../includes/layout/header.php';
?>

<h2><i class="bi bi-table"></i> Gradebooks</h2>
<p class="muted">Review learner attempts and grade essay or assignment answers. Choose an assessment.</p>

<?php if ($byCourse === []): ?>
    <div class="alert alert-info">None of your courses contain a quiz, exam, survey, or assignment yet.</div>
<?php else: ?>
    <?php foreach ($byCourse as $entry): ?>
        <?php $course = $entry['course']; ?>
        <div class="card" style="margin-bottom:16px;">
            <h3 style="margin-top:0;"><?= e($course['title']) ?></h3>
            <table style="width:100%; border-collapse:collapse;">
                <tr style="text-align:left; border-bottom:2px solid var(--border);">
                    <th>Assessment</th><th>Type</th><th>Chapter</th><th></th>
                </tr>
                <?php foreach ($entry['items'] as $item): $lesson = $item['lesson']; ?>
                    <tr style="border-bottom:1px solid #eee;">
                        <td style="padding:6px 0;"><?= e($lesson['title']) ?></td>
                        <td><?= e(LessonService::TYPES[$lesson['lesson_type']] ?? $lesson['lesson_type']) ?></td>
                        <td class="muted"><?= e($item['chapter']) ?></td>
                        <td style="text-align:right;">
                            <a class="btn btn-secondary" href="/lessons/gradebook.php?c=<?= e(LessonService::publicId($lesson)) ?>">
                                <i class="bi bi-table"></i> Open gradebook
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
