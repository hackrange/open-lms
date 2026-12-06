<?php
/**
 * Course glossary editor: the terms this course explains, and what they mean.
 *
 * Author: Tim Rice
 *
 * Every action re-resolves the course from its public token and re-checks
 * CourseService::canManage(); GlossaryService scopes each write to the course.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\GlossaryService;
use Lms\Security;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to edit this course.');
}
$courseId    = (int) $course['id'];
$courseToken = CourseService::publicId($course);
$selfUrl     = '/courses/glossary-edit.php?c=' . $courseToken;

$error   = '';
$notice  = '';
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_term') {
        $error = GlossaryService::save(
            $courseId,
            (int) ($_POST['term_id'] ?? 0) ?: null,
            (string) ($_POST['term'] ?? ''),
            (string) ($_POST['aliases'] ?? ''),
            (string) ($_POST['definition'] ?? ''),
            $uid
        );
        if ($error === '') {
            redirect($selfUrl . '&saved=1');
        }
        // Keep what the author typed on screen.
        $editing = [
            'id'         => (int) ($_POST['term_id'] ?? 0),
            'term'       => (string) ($_POST['term'] ?? ''),
            'aliases'    => (string) ($_POST['aliases'] ?? ''),
            'definition' => (string) ($_POST['definition'] ?? ''),
        ];
    }

    if ($action === 'delete_term') {
        GlossaryService::delete($courseId, (int) ($_POST['term_id'] ?? 0), $uid);
        redirect($selfUrl . '&deleted=1');
    }

    if ($action === 'import_terms') {
        $result = GlossaryService::importText($courseId, (string) ($_POST['bulk'] ?? ''), $uid);
        $notice = $result['saved'] . ' term' . ($result['saved'] === 1 ? '' : 's') . ' saved.';
        if ($result['failed'] > 0) {
            $error = $result['failed'] . ' line' . ($result['failed'] === 1 ? '' : 's')
                   . ' could not be used. ' . implode(' ', $result['errors']);
        }
    }
}

// Prefill from the row, and only when it belongs to this course.
if ($editing === null && !empty($_GET['edit'])) {
    $row = GlossaryService::getById($courseId, (int) $_GET['edit']);
    if ($row !== null) {
        $editing = [
            'id'         => (int) $row['id'],
            'term'       => (string) $row['term'],
            'aliases'    => (string) $row['aliases'],
            'definition' => (string) $row['definition'],
        ];
    }
}

if (!empty($_GET['saved'])) {
    $notice = 'Term saved.';
}
if (!empty($_GET['deleted'])) {
    $notice = 'Term deleted.';
}

$terms = GlossaryService::listByCourse($courseId);

$pageTitle   = 'Glossary: ' . $course['title'];
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<p>
    <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-arrow-left"></i> Back to the course editor
    </a>
    <a class="btn btn-secondary" href="/courses/glossary.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-eye"></i> See it as a learner does
    </a>
</p>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><i class="bi bi-exclamation-triangle"></i> <?= e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
    <div class="alert alert-success"><i class="bi bi-check2-circle"></i> <?= e($notice) ?></div>
<?php endif; ?>

<div class="alert alert-info">
    <i class="bi bi-info-circle"></i> Wherever a lesson in this course mentions one of these terms, the
    first mention becomes a link. A learner clicks it and reads the definition without leaving the page.
</div>

<!-- Add or edit one term -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-journal-plus"></i> <?= $editing !== null && ($editing['id'] ?? 0) > 0 ? 'Edit term' : 'Add a term' ?></h3>
    <form method="post" action="<?= e($selfUrl) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_term">
        <input type="hidden" name="term_id" value="<?= e((string) ($editing['id'] ?? 0)) ?>">
        <div class="form-group">
            <label for="term">Term</label>
            <input class="form-control" type="text" id="term" name="term" required
                   maxlength="<?= e((string) GlossaryService::MAX_TERM) ?>"
                   value="<?= e((string) ($editing['term'] ?? '')) ?>"
                   placeholder="attack surface">
        </div>
        <div class="form-group">
            <label for="aliases">Also matches (optional)</label>
            <input class="form-control" type="text" id="aliases" name="aliases" maxlength="255"
                   value="<?= e((string) ($editing['aliases'] ?? '')) ?>"
                   placeholder="SIEM, security information and event management">
            <small class="muted">Other spellings that mean the same thing, separated by commas.
                Simple plurals are matched for you.</small>
        </div>
        <div class="form-group">
            <label for="definition">Definition</label>
            <textarea class="form-control" id="definition" name="definition" rows="6" required
                      maxlength="<?= e((string) GlossaryService::MAX_DEFINITION) ?>"
                      placeholder="Plain language, as if you were explaining it to someone on their first day."><?= e((string) ($editing['definition'] ?? '')) ?></textarea>
            <small class="muted">Plain text. Blank lines become paragraphs.</small>
        </div>
        <button class="btn" type="submit"><i class="bi bi-check-lg"></i> Save term</button>
        <?php if ($editing !== null && ($editing['id'] ?? 0) > 0): ?>
            <a class="btn btn-secondary" href="<?= e($selfUrl) ?>">Cancel</a>
        <?php endif; ?>
    </form>
</div>

<!-- Bulk load -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-upload"></i> Paste in several terms</h3>
    <p class="muted" style="margin-top:0;">One term per line, as
        <code>term | definition</code>, or <code>term | other spellings | definition</code>.
        A term that already exists is updated rather than duplicated.</p>
    <form method="post" action="<?= e($selfUrl) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="import_terms">
        <div class="form-group">
            <textarea class="form-control" name="bulk" rows="6"
                      placeholder="phishing | A fake message that tries to trick you into handing over a password or clicking something harmful."></textarea>
        </div>
        <button class="btn btn-secondary" type="submit"><i class="bi bi-plus-lg"></i> Add these terms</button>
    </form>
</div>

<!-- The glossary itself -->
<div class="card">
    <h3><i class="bi bi-book"></i> Terms in this course (<?= e((string) count($terms)) ?>)</h3>
    <?php if ($terms === []): ?>
        <p class="muted">No terms yet. Add the first one above.</p>
    <?php else: ?>
        <table class="table" style="width:100%;">
            <thead>
                <tr>
                    <th style="width:22%;">Term</th>
                    <th>Definition</th>
                    <th style="width:110px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($terms as $row): ?>
                    <tr>
                        <td>
                            <strong><?= e((string) $row['term']) ?></strong>
                            <?php if (trim((string) $row['aliases']) !== ''): ?>
                                <div class="muted" style="font-size:0.8rem;"><?= e((string) $row['aliases']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:0.9rem;"><?= nl2br(e((string) $row['definition'])) ?></td>
                        <td>
                            <div style="display:flex; gap:6px;">
                                <a class="btn btn-secondary" title="Edit this term"
                                   href="<?= e($selfUrl) ?>&edit=<?= e((string) $row['id']) ?>#term"><i class="bi bi-pencil"></i></a>
                                <form method="post" action="<?= e($selfUrl) ?>" style="margin:0;"
                                      data-confirm="Delete &quot;<?= e((string) $row['term']) ?>&quot; from this glossary?"
                                      data-confirm-title="Delete term" data-confirm-button="Delete" data-confirm-danger>
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_term">
                                    <input type="hidden" name="term_id" value="<?= e((string) $row['id']) ?>">
                                    <button class="btn btn-secondary" type="submit" title="Delete this term"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
