<?php
/**
 * Course glossary for learners: every term this course explains, in one place.
 *
 * Author: Tim Rice
 *
 * Glossary links without JavaScript and in-course search hits land here, so
 * each term has its own anchor (#g-<slug>). Access is checked with
 * CourseService::canViewContent(), like the course page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\FlashcardService;
use Lms\GlossaryService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null) {
    http_response_code(404);
    exit('Course not found.');
}
if (!CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this course.');
}

$courseToken = CourseService::publicId($course);
$terms       = GlossaryService::listByCourse((int) $course['id']);
// Terms the learner already keeps as flashcards.
$saved       = FlashcardService::savedGlossaryIds($uid, (int) $course['id']);

$byLetter = [];
foreach ($terms as $term) {
    $letter = strtoupper(mb_substr((string) $term['term'], 0, 1));
    if (!preg_match('/^[A-Z]$/', $letter)) {
        $letter = '#';
    }
    $byLetter[$letter][] = $term;
}
ksort($byLetter);

$pageTitle   = 'Glossary: ' . $course['title'];
$currentPage = '';
$navCourse   = $course;
require __DIR__ . '/../includes/layout/header.php';
?>

<div style="display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:14px; flex-wrap:wrap;">
    <a class="muted" href="/courses/view.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-arrow-left"></i> <?= e((string) $course['title']) ?>
    </a>
    <?php if (CourseService::canManage($uid, $course)): ?>
        <a class="btn btn-secondary" href="/courses/glossary-edit.php?c=<?= e($courseToken) ?>">
            <i class="bi bi-pencil"></i> Edit the glossary
        </a>
    <?php endif; ?>
</div>

<?php if ($terms === []): ?>
    <div class="alert alert-info"><i class="bi bi-book"></i> This course does not have a glossary yet.</div>
<?php else: ?>
    <p class="muted">Every word this course explains, in plain language. Terms are linked inside the
        lessons too, so you can look one up without losing your place. Save the ones you want to
        drill into <a href="/flashcards.php">your flashcards</a>.</p>

    <div class="glossary-jump">
        <?php foreach (array_keys($byLetter) as $letter): ?>
            <a href="#letter-<?= e($letter === '#' ? 'other' : $letter) ?>"><?= e($letter) ?></a>
        <?php endforeach; ?>
    </div>

    <?php foreach ($byLetter as $letter => $group): ?>
        <div class="card" style="margin-bottom:16px;">
            <h3 id="letter-<?= e($letter === '#' ? 'other' : $letter) ?>" style="margin-top:0;"><?= e($letter) ?></h3>
            <dl class="glossary-list">
                <?php foreach ($group as $term): ?>
                    <?php $isSaved = isset($saved[(int) $term['id']]); ?>
                    <dt id="g-<?= e(GlossaryService::slug((string) $term['term'])) ?>">
                        <?= e((string) $term['term']) ?>
                        <?php // Keep this term as a flashcard. A plain form, so
                              // it works with JavaScript switched off. ?>
                        <?php if ($isSaved): ?>
                            <span class="muted glossary-saved"><i class="bi bi-bookmark-check-fill"></i> In your flashcards</span>
                        <?php else: ?>
                            <form method="post" action="/flashcard-add.php" class="glossary-save-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="c" value="<?= e($courseToken) ?>">
                                <input type="hidden" name="glossary_id" value="<?= e((string) $term['id']) ?>">
                                <button class="btn btn-secondary btn-sm" type="submit"
                                        title="Save this term as a flashcard">
                                    <i class="bi bi-bookmark-plus"></i> Save as flashcard
                                </button>
                            </form>
                        <?php endif; ?>
                    </dt>
                    <dd><?= nl2br(e((string) $term['definition'])) ?></dd>
                <?php endforeach; ?>
            </dl>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
