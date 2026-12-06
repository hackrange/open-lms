<?php
/**
 * The glossary definition modal that a linked term opens.
 *
 * Author: Tim Rice
 *
 * Expects in scope: $glossaryUsed (slug => row, the terms the renderer
 * linked) and $course. Definitions stay escaped plain text; the script copies
 * them as text, never as markup.
 */

declare(strict_types=1);

if (!defined('APP_ROOT') || empty($glossaryUsed) || !is_array($glossaryUsed)) {
    return;
}

// Terms this learner already saved as flashcards.
$glossarySaved = \Lms\FlashcardService::savedGlossaryIds(
    (int) (currentUser()['id'] ?? 0),
    (int) $course['id']
);
?>
<div id="glossaryData" hidden>
    <?php foreach ($glossaryUsed as $glossarySlug => $glossaryEntry): ?>
        <div data-glossary-term="<?= e((string) $glossarySlug) ?>"
             data-glossary-title="<?= e((string) $glossaryEntry['term']) ?>"
             data-glossary-id="<?= e((string) $glossaryEntry['id']) ?>"
             data-glossary-saved="<?= isset($glossarySaved[(int) $glossaryEntry['id']]) ? '1' : '0' ?>"><?= nl2br(e((string) $glossaryEntry['definition'])) ?></div>
    <?php endforeach; ?>
</div>

<div class="modal-overlay glossary-modal" id="glossaryModal" role="dialog" aria-modal="true"
     aria-labelledby="glossaryModalTitle" hidden>
    <div class="modal-box glossary-box">
        <div class="glossary-box-head">
            <h3 class="modal-title" id="glossaryModalTitle"></h3>
            <button type="button" class="glossary-close" id="glossaryClose" aria-label="Close">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <div class="glossary-box-body" id="glossaryModalBody" tabindex="0"></div>
        <div class="modal-actions" data-course="<?= e(\Lms\CourseService::publicId($course)) ?>"
             data-csrf="<?= e(csrfToken()) ?>">
            <a class="btn btn-secondary" id="glossaryAll"
               href="/courses/glossary.php?c=<?= e(\Lms\CourseService::publicId($course)) ?>">
                <i class="bi bi-book"></i> All terms
            </a>
            <?php // Saves the term to this learner's own flashcards, without
                  // leaving the lesson. See assets/js/glossary.js. ?>
            <button type="button" class="btn btn-secondary" id="glossarySave">
                <i class="bi bi-bookmark-plus"></i> <span id="glossarySaveLabel">Save as flashcard</span>
            </button>
            <button type="button" class="btn" id="glossaryDone">Got it</button>
        </div>
    </div>
</div>

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/glossary.js')) ?>"></script>
