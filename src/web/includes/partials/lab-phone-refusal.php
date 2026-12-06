<?php
/**
 * Refusal page for a live lab launched from a phone.
 *
 * Author: Tim Rice
 *
 * The caller exits after requiring this. Set $refusalJson first when
 * answering a fetch, to get a JSON error instead of HTML. See Lms\Device.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    return;
}

$labPhoneMessage = 'Live labs need a computer. Open this lesson on a laptop or desktop to start the lab.';

if (!empty($refusalJson)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => $labPhoneMessage]);
    return;
}

$pageTitle   = 'Open this lab on a computer';
$currentPage = '';
require APP_ROOT . '/includes/layout/header.php';
?>
<div class="card" style="max-width:640px;">
    <h3 style="margin-top:0;"><i class="bi bi-laptop"></i> This lab needs a computer</h3>
    <p>
        A live lab is a full remote desktop or terminal. It needs a keyboard with
        Ctrl, Alt, Esc and Tab, and a screen wide enough to work in, so it does
        not run on a phone.
    </p>
    <p class="muted">
        Open this lesson on a laptop or desktop and the lab will start there.
        The rest of the course, including the reading, video and quizzes, works
        on this device.
    </p>
    <p style="margin-bottom:0;">
        <a class="btn" href="/index.php"><i class="bi bi-house-door"></i> Back to dashboard</a>
    </p>
</div>
<?php require APP_ROOT . '/includes/layout/footer.php'; ?>
