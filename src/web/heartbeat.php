<?php
/**
 * Activity heartbeat for the session clock in the header (see
 * assets/js/activity.js). POST adds the capped gap since the previous beat;
 * GET returns a fresh CSRF token and the running total.
 *
 * The gap is measured from the beat held in the session, not from
 * login_sessions.last_seen_at, which every authenticated request touches.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\ActivitySettings;
use Lms\Auth;
use Lms\Database;
use Lms\Security;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$user = Auth::currentUser();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Signed out.']);
    exit;
}

$lsId = (int) ($_SESSION['login_session_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        'ok'     => true,
        'token'  => Security::csrfToken(),
        'active' => Auth::activeSeconds(),
    ]);
    exit;
}

if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}

$now  = time();
$prev = (int) ($_SESSION['__last_beat'] ?? $_SESSION['auth_at'] ?? $now);
$gap  = max(0, min($now - $prev, ActivitySettings::gapCapSeconds()));
$_SESSION['__last_beat'] = $now;

if ($lsId > 0 && $gap > 0) {
    Database::run(
        'UPDATE login_sessions
            SET active_seconds = active_seconds + ?
          WHERE id = ? AND user_id = ? AND ended_at IS NULL',
        [$gap, $lsId, (int) $user['id']]
    );
}

echo json_encode(['ok' => true, 'active' => Auth::activeSeconds()]);
