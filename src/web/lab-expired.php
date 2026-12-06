<?php
/**
 * Lab session ended.  Apache routes here when a /lab/<ticket>/ request names a
 * ticket that is not in the reverse-proxy map.  Answers 410 so the Guacamole
 * client stops polling, with a page that explains what happened.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// The lab address must never get an LMS session; decide before init.php.
$labOriginRaw = (string) ($_SERVER['LMS_LAB_ORIGIN'] ?? ($_SERVER['REDIRECT_LMS_LAB_ORIGIN'] ?? ''));
$labHostName  = strtolower((string) parse_url($labOriginRaw, PHP_URL_HOST));
$onLabHost    = $labHostName !== ''
    && strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) === $labHostName;
if ($onLabHost) {
    define('LMS_NO_SESSION', true);
}

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;

// 410, not 403: a definitive status stops the client polling.
http_response_code(410);
header('Cache-Control: no-store');

// Guacamole's XHR calls get JSON, before the auth check: the LMS session may
// have lapsed along with the lab.
$uri    = (string) ($_SERVER['REQUEST_URI'] ?? '');
$accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
$isApi  = str_contains($uri, '/api/')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));

if ($isApi) {
    header('Content-Type: application/json');
    echo json_encode([
        'error'   => 'lab_session_ended',
        'message' => 'This lab session has ended.  Start a new lab from the lesson.',
    ]);
    exit;
}

if ($onLabHost) {
    // Plain page with a link back; no LMS layout is served on this address.
    $lmsUrl = rtrim((string) \Lms\Config::get('app.url', ''), '/');
    $nonce  = cspNonce();
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Lab session ended</title><style nonce="' . e($nonce) . '">'
       . 'body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;max-width:560px;margin:12vh auto;padding:0 20px;color:#0E0E0E}'
       . 'a.btn{display:inline-block;margin-top:10px;padding:10px 18px;background:#D71105;color:#fff;text-decoration:none;border-radius:6px;font-weight:600}'
       . '</style></head><body><h2>This lab session has ended</h2>'
       . '<p>Lab environments run for a set length of time and are removed when it is up. '
       . 'This tab was open past that point, so the machine behind it is already gone.</p>'
       . '<p>Start a new lab from its lesson.</p>';
    if (preg_match('#^https?://#', $lmsUrl) === 1) {
        echo '<p><a class="btn" href="' . e($lmsUrl) . '/">Back to the LMS</a></p>';
    }
    echo '</body></html>';
    exit;
}

$user = Acl::requireAuth();

$pageTitle   = 'Lab session ended';
$currentPage = '';
require __DIR__ . '/includes/layout/header.php';
?>

<div class="card">
    <h3><i class="bi bi-hourglass-bottom"></i> This lab session has ended</h3>

    <p>
        Lab environments run for a set length of time and are torn down when it is up, so nothing is left
        running on a lab server after you have finished with it.  This tab was open past that point, so the
        machine behind it is already gone.
    </p>

    <p class="muted">
        Nothing is wrong with your account and nothing you saved in the LMS is affected.  Work left inside the
        lab machine itself does not survive, which is what a disposable lab is meant to do.
    </p>

    <p>
        To pick up where you left off, go back to the lesson and start a new lab.
    </p>

    <p>
        <a class="btn" href="/courses/my-courses.php"><i class="bi bi-arrow-left"></i> Back to my courses</a>
    </p>
</div>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
