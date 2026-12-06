<?php
/**
 * A team's answer to the question the room is currently on, and joining a team.
 *
 * The run is resolved from the learner's cohorts, never from the request.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\TtxService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}
if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Bad token.']);
    exit;
}

$run = null;
foreach (TtxService::groupIdsForUser($uid) as $gid) {
    $run = TtxService::liveRunForGroup($gid);
    if ($run !== null) {
        break;
    }
}

if ($run === null) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'No exercise is running for your class.']);
    exit;
}

$runId = (int) $run['id'];

// Join once; the team then lives in the session.
if (($_POST['action'] ?? '') === 'join') {
    $teamId = TtxService::joinTeam($runId, (string) ($_POST['team'] ?? ''), $uid);
    if ($teamId === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Give your team a short name or number.']);
        exit;
    }

    $_SESSION['ttx_team'][$runId] = $teamId;
    echo json_encode(['ok' => true, 'team' => $teamId]);
    exit;
}

$teamId = isset($_SESSION['ttx_team'][$runId]) ? (int) $_SESSION['ttx_team'][$runId] : 0;
if ($teamId === 0) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'Join a team first.']);
    exit;
}

$options = $_POST['options'] ?? [];
if (!is_array($options)) {
    $options = [];
}

$saved = TtxService::answer(
    $runId,
    $teamId,
    (int) ($_POST['question_id'] ?? 0),
    $options,
    isset($_POST['text']) ? (string) $_POST['text'] : null
);

if (!$saved) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'That question is closed.']);
    exit;
}

echo json_encode(['ok' => true]);
