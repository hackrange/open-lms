<?php
/**
 * My Flashcards: the terms a learner saved while reading, with their own notes.
 * Cards are always fetched by the session's own user id.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\FlashcardService;
use Lms\GlossaryService;
use Lms\Security;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');
    $cardId = (int) ($_POST['card_id'] ?? 0);

    $done = '';
    if ($action === 'save_notes') {
        FlashcardService::setNotes($uid, $cardId, (string) ($_POST['notes'] ?? ''));
        $done = 'saved';
    } elseif ($action === 'delete_card') {
        FlashcardService::remove($uid, $cardId);
        $done = 'removed';
    }
    redirect('/flashcards.php' . ($done !== '' ? '?done=' . $done : ''));
}

// Message comes from a fixed list, never from the query string.
$notice = [
    'saved'   => 'Note saved.',
    'removed' => 'Card removed.',
][(string) ($_GET['done'] ?? '')] ?? '';

// Optional course filter; an unknown id simply matches nothing.
$courses  = FlashcardService::coursesForUser($uid);
$filterId = isset($_GET['course']) ? (int) $_GET['course'] : null;
$cards    = FlashcardService::listForUser($uid, $filterId);

$pageTitle   = 'My Flashcards';
$currentPage = 'flashcards';
require __DIR__ . '/includes/layout/header.php';
?>

<?php if ($notice !== ''): ?>
    <div class="alert alert-success"><i class="bi bi-check2-circle"></i> <?= e($notice) ?></div>
<?php endif; ?>

<?php if ($cards === [] && $filterId === null): ?>
    <div class="alert alert-info">
        <i class="bi bi-card-text"></i> You have no flashcards yet. While you are reading a lesson, click any
        underlined glossary term and choose <strong>Save as flashcard</strong>. The terms you save show up here
        so you can go over them later.
    </div>
<?php else: ?>
    <p class="muted">Click a card to flip it. Add your own note in your own words: that is the part that makes
        it stick.</p>

    <?php if (count($courses) > 1): ?>
        <div class="flashcard-filters">
            <a class="btn <?= $filterId === null ? '' : 'btn-secondary' ?>" href="/flashcards.php">All courses</a>
            <?php foreach ($courses as $c): ?>
                <a class="btn <?= $filterId === (int) $c['id'] ? '' : 'btn-secondary' ?>"
                   href="/flashcards.php?course=<?= e((string) $c['id']) ?>">
                    <?= e((string) $c['title']) ?> (<?= e((string) $c['cards']) ?>)
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($cards === []): ?>
        <div class="alert alert-info">No cards in that course yet.</div>
    <?php endif; ?>

    <div class="flashcard-grid">
        <?php foreach ($cards as $card): ?>
            <?php
            $cardId   = (int) $card['id'];
            $hasEntry = $card['definition'] !== null;
            $slug     = GlossaryService::slug((string) $card['term']);
            ?>
            <div class="flashcard" data-flashcard>
                <div class="flashcard-face">
                    <button type="button" class="flashcard-flip" aria-expanded="false">
                        <span class="flashcard-term"><?= e((string) $card['term']) ?></span>
                        <span class="flashcard-hint"><i class="bi bi-arrow-repeat"></i>
                            <span class="flashcard-hint-text">Show the definition</span></span>
                    </button>
                    <div class="flashcard-back" hidden>
                        <?php if ($hasEntry): ?>
                            <?= nl2br(e((string) $card['definition'])) ?>
                        <?php else: ?>
                            <span class="muted">This term is no longer in the course glossary. Your note is kept below.</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="flashcard-meta">
                    <a href="/courses/glossary.php?c=<?= e((string) $card['course_token']) ?>#g-<?= e($slug) ?>">
                        <i class="bi bi-journal-text"></i> <?= e((string) $card['course_title']) ?>
                    </a>
                </div>

                <form method="post" action="/flashcards.php" class="flashcard-notes">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_notes">
                    <input type="hidden" name="card_id" value="<?= e((string) $cardId) ?>">
                    <label for="notes-<?= e((string) $cardId) ?>">Your note</label>
                    <textarea class="form-control" id="notes-<?= e((string) $cardId) ?>" name="notes" rows="3"
                              maxlength="<?= e((string) FlashcardService::MAX_NOTES) ?>"
                              placeholder="Say it back in your own words."><?= e((string) $card['notes']) ?></textarea>
                    <?php // Notes are stripped of markup on save and escaped on output
                          // (see FlashcardService::cleanNotes), quietly. ?>
                    <div class="flashcard-actions">
                        <button class="btn btn-secondary" type="submit"><i class="bi bi-save"></i> Save note</button>
                    </div>
                </form>

                <form method="post" action="/flashcards.php" class="flashcard-remove"
                      data-confirm="Remove &quot;<?= e((string) $card['term']) ?>&quot; from your flashcards? Your note goes with it."
                      data-confirm-title="Remove card" data-confirm-button="Remove" data-confirm-danger>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_card">
                    <input type="hidden" name="card_id" value="<?= e((string) $cardId) ?>">
                    <button class="btn btn-secondary" type="submit" title="Remove this card"><i class="bi bi-trash"></i></button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/flashcards.js')) ?>"></script>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
