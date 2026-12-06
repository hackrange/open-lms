<?php
/**
 * The three-pane mail client markup, shared by the full page and the pop-out
 * window (mail.php). Expects $popout (bool). Driven by mail.js / mail-compose.js.
 *
 * Author: Tim Rice
 */
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
$popout = !empty($popout);
?>
<div class="mailapp<?= $popout ? ' mail-popout' : '' ?>" id="mailapp"
     data-me="<?= e(strtolower((string) ($user['email'] ?? ''))) ?>">

    <div class="mail-toolbar">
        <button type="button" class="btn btn-sm" id="mail-compose"><i class="bi bi-pencil-square"></i> New message</button>
        <button type="button" class="btn btn-secondary btn-sm" id="mail-refresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
        <button type="button" class="btn btn-secondary btn-sm" id="mail-signature-btn" title="Edit your signature"><i class="bi bi-pen"></i> Signature</button>
        <form class="mail-search" id="mail-search-form" autocomplete="off">
            <input type="search" id="mail-search" placeholder="Search mail" aria-label="Search mail">
        </form>
        <a class="mail-outlook" href="https://outlook.office.com/mail/" target="_blank" rel="noopener noreferrer" title="Open full Outlook"><i class="bi bi-box-arrow-up-right"></i> Outlook</a>
    </div>

    <div class="mail-body">
        <nav class="mail-folders" id="mail-folders" aria-label="Mail folders"></nav>

        <section class="mail-list" id="mail-list" aria-label="Messages">
            <div class="mail-list-head">
                <label class="mail-selall" title="Select all in this view">
                    <input type="checkbox" id="mail-selectall"> <span id="mail-selcount">Select all</span>
                </label>
                <div class="mail-bulk" id="mail-bulk" hidden>
                    <button type="button" class="btn btn-secondary btn-sm" data-bulk="read" title="Mark as read"><i class="bi bi-envelope-open"></i></button>
                    <button type="button" class="btn btn-secondary btn-sm" data-bulk="unread" title="Mark as unread"><i class="bi bi-envelope"></i></button>
                    <button type="button" class="btn btn-secondary btn-sm" data-bulk="flag" title="Flag"><i class="bi bi-flag"></i></button>
                    <button type="button" class="btn btn-secondary btn-sm" data-bulk="archive" title="Archive"><i class="bi bi-archive"></i></button>
                    <button type="button" class="btn btn-secondary btn-sm" id="mail-bulk-forward" title="Forward selected"><i class="bi bi-forward"></i></button>
                    <select class="mail-moveto" id="mail-moveto" title="Move to folder" aria-label="Move to folder"></select>
                    <button type="button" class="btn btn-secondary btn-sm" data-bulk="delete" title="Delete"><i class="bi bi-trash"></i></button>
                </div>
            </div>
            <div class="mail-list-inner" id="mail-list-inner"></div>
            <button type="button" class="btn btn-secondary btn-sm mail-more" id="mail-more" hidden>Load more</button>
        </section>

        <section class="mail-reading" id="mail-reading" aria-label="Message">
            <div class="mail-empty" id="mail-empty"><i class="bi bi-envelope-open"></i><p>Select a message to read. Double-click to open it in a window.</p></div>
            <div class="mail-msg" id="mail-msg" hidden>
                <div class="mail-msg-head">
                    <h2 id="msg-subject"></h2>
                    <div class="mail-msg-meta">
                        <div><strong id="msg-from"></strong> <span class="muted" id="msg-fromaddr"></span></div>
                        <div class="muted" id="msg-to"></div>
                        <div class="muted" id="msg-date"></div>
                    </div>
                    <ul class="mail-attachments" id="msg-attachments"></ul>
                    <div class="mail-msg-actions">
                        <button type="button" class="btn btn-sm" data-reply="reply"><i class="bi bi-reply"></i> Reply</button>
                        <button type="button" class="btn btn-sm" data-reply="replyAll"><i class="bi bi-reply-all"></i> Reply all</button>
                        <button type="button" class="btn btn-sm" data-reply="forward"><i class="bi bi-forward"></i> Forward</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="msg-delete" title="Delete"><i class="bi bi-trash"></i> Delete</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="msg-headers" title="View the internet message headers"><i class="bi bi-list-columns"></i> Headers</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="msg-popout" title="Open in a window"><i class="bi bi-box-arrow-up-right"></i> Pop out</button>
                        <a class="btn btn-secondary btn-sm" id="msg-outlook" target="_blank" rel="noopener noreferrer"><i class="bi bi-microsoft"></i> Outlook</a>
                    </div>
                </div>
                <iframe class="mail-frame" id="mail-frame" title="Message body"
                        sandbox="allow-popups allow-popups-to-escape-sandbox"
                        referrerpolicy="no-referrer"></iframe>
            </div>
        </section>
    </div>

    <?php require __DIR__ . '/mail-compose.php'; ?>

    <?php // Raw internet headers for the open message. ?>
    <div class="mail-sig-overlay" id="mail-headers-overlay" hidden>
        <div class="mail-sig" role="dialog" aria-modal="true" aria-label="Message headers">
            <div class="mail-compose-head">
                <span>Message headers</span>
                <button type="button" class="mail-compose-close" id="headers-close" aria-label="Close">&times;</button>
            </div>
            <div class="mail-sig-inner">
                <div class="mail-headers-actions">
                    <button type="button" class="btn btn-secondary btn-sm" id="headers-copy"><i class="bi bi-clipboard"></i> Copy all</button>
                    <span class="mail-compose-status" id="headers-status" role="status"></span>
                </div>
                <div class="mail-headers is-plain" id="headers-text">Loading...</div>
            </div>
        </div>
    </div>

    <?php // Signature editor: the same rich surface as the composer, kept simple. ?>
    <div class="mail-sig-overlay" id="mail-sig-overlay" hidden>
        <div class="mail-sig" role="dialog" aria-modal="true" aria-label="Email signature">
            <div class="mail-compose-head">
                <span>Your signature</span>
                <button type="button" class="mail-compose-close" id="sig-close" aria-label="Close">&times;</button>
            </div>
            <div class="mail-sig-inner">
                <div class="mail-compose-toolbar">
                    <button type="button" data-sigcmd="bold" title="Bold"><i class="bi bi-type-bold"></i></button>
                    <button type="button" data-sigcmd="italic" title="Italic"><i class="bi bi-type-italic"></i></button>
                    <button type="button" data-sigcmd="underline" title="Underline"><i class="bi bi-type-underline"></i></button>
                    <button type="button" data-sigcmd="createLink" title="Link"><i class="bi bi-link-45deg"></i></button>
                </div>
                <div class="mail-compose-body" id="sig-body" contenteditable="true"></div>
                <label class="mail-sig-opt"><input type="checkbox" id="sig-new" checked> Add to new messages</label>
                <label class="mail-sig-opt"><input type="checkbox" id="sig-reply" checked> Add to replies and forwards</label>
                <div class="mail-compose-foot">
                    <button type="button" class="btn btn-sm" id="sig-save"><i class="bi bi-save"></i> Save</button>
                    <span class="mail-compose-status" id="sig-status" role="status"></span>
                </div>
            </div>
        </div>
    </div>
</div>
