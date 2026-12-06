<?php
/**
 * Compose / reply overlay, shared by the mail client (mail.php) and the
 * single-message pop-out window (mail-view.php). Driven by mail-compose.js,
 * which reads the CSRF token from the overlay's data attribute.
 *
 * Author: Tim Rice
 */
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
?>
<div class="mail-compose-overlay" id="mail-compose-overlay" data-csrf="<?= e(\Lms\Security::csrfToken()) ?>" hidden>
    <div class="mail-compose" role="dialog" aria-modal="true" aria-label="Compose message">
        <div class="mail-compose-head">
            <span id="compose-title">New message</span>
            <span class="mail-compose-head-actions">
                <button type="button" class="mail-compose-pop" id="compose-popout"
                        title="Open this message in its own window">
                    <i class="bi bi-box-arrow-up-right"></i>
                </button>
                <button type="button" class="mail-compose-close" id="compose-close" aria-label="Close">&times;</button>
            </span>
        </div>
        <form id="compose-form">
            <input type="hidden" id="compose-mode" value="new">
            <input type="hidden" id="compose-id" value="">
            <label>To <input type="text" id="compose-to" placeholder="name@example.com"></label>
            <label>Cc <input type="text" id="compose-cc" placeholder="Optional"></label>
            <label>Subject <input type="text" id="compose-subject"></label>
            <div class="mail-compose-toolbar">
                <button type="button" data-cmd="bold" title="Bold"><i class="bi bi-type-bold"></i></button>
                <button type="button" data-cmd="italic" title="Italic"><i class="bi bi-type-italic"></i></button>
                <button type="button" data-cmd="underline" title="Underline"><i class="bi bi-type-underline"></i></button>
                <button type="button" data-cmd="insertUnorderedList" title="List"><i class="bi bi-list-ul"></i></button>
                <button type="button" data-cmd="createLink" title="Link"><i class="bi bi-link-45deg"></i></button>
                <button type="button" id="compose-attach-btn" title="Attach files"><i class="bi bi-paperclip"></i></button>
            </div>
            <div class="mail-compose-body" id="compose-body" contenteditable="true"></div>
            <input type="file" id="compose-files" multiple hidden>
            <ul class="mail-attach-list" id="compose-attach-list"></ul>
            <div class="mail-compose-foot">
                <button type="submit" class="btn btn-sm" id="compose-send"><i class="bi bi-send"></i> Send</button>
                <button type="button" class="btn btn-secondary btn-sm" id="compose-save"
                        title="Save to Drafts. This also happens on its own as you write."><i class="bi bi-save"></i> Save draft</button>
                <button type="button" class="btn btn-secondary btn-sm" id="compose-discard"
                        title="Throw this message away" hidden><i class="bi bi-trash"></i> Discard</button>
                <span class="mail-compose-status" id="compose-status" role="status"></span>
            </div>
            <input type="hidden" id="compose-draft-id" value="">
        </form>
    </div>
</div>
