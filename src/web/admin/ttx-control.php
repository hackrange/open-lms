<?php
/**
 * Instructor control for a live tabletop: start, reveal, advance, back, close.
 *
 * Every action re-checks that the actor may drive this cohort. Answers JSON.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\TtxService;
use Lms\AuditLog;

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

$action = (string) ($_POST['action'] ?? '');

/** Refuse anything this user may not drive. */
$deny = static function (): void {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'You may not control this exercise.']);
    exit;
};

if ($action === 'start') {
    $scenarioId = (int) ($_POST['scenario_id'] ?? 0);
    $groupId    = (int) ($_POST['group_id'] ?? 0);

    if (!TtxService::canControl($uid, $groupId)) {
        $deny();
    }
    if (TtxService::scenario($scenarioId) === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Scenario not found.']);
        exit;
    }

    $runId = TtxService::startRun($scenarioId, $groupId, $uid);
    AuditLog::record('ttx.start', $uid, 'run', $runId, sprintf('scenario=%d group=%d', $scenarioId, $groupId));

    echo json_encode(['ok' => true, 'run_id' => $runId]);
    exit;
}

// Every other action works on an existing run.
$runId = (int) ($_POST['run_id'] ?? 0);
$run   = TtxService::run($runId);

if ($run === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Run not found.']);
    exit;
}
if (!TtxService::canControl($uid, (int) $run['group_id'])) {
    $deny();
}

switch ($action) {
    case 'reveal':
        TtxService::reveal($runId);
        break;

    case 'advance':
        TtxService::advance($runId);
        break;

    case 'back':
        TtxService::back($runId);
        break;

    case 'close':
        TtxService::close($runId);
        AuditLog::record('ttx.close', $uid, 'run', $runId, null);
        break;

    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
        exit;
}

$fresh = TtxService::run($runId);

echo json_encode([
    'ok'       => true,
    'status'   => $fresh['status'],
    'phase'    => $fresh['phase'],
    'question' => $fresh['current_question_id'] === null ? null : (int) $fresh['current_question_id'],
]);
