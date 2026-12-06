<?php
/**
 * Live state of a tabletop run, for a student: only the current question of
 * their own cohort, with tiers and reveal text held back until the reveal.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\TtxService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// The run comes from the learner's cohorts, so there is no id to tamper with.
$groupIds = TtxService::groupIdsForUser($uid);
$run      = null;
foreach ($groupIds as $gid) {
    $run = TtxService::liveRunForGroup($gid);
    if ($run !== null) {
        break;
    }
}

if ($run === null) {
    echo json_encode(['ok' => true, 'live' => false]);
    exit;
}

$questions = TtxService::questions((int) $run['scenario_id']);
$currentId = (int) ($run['current_question_id'] ?? 0);

$current = null;
$index   = 0;
foreach ($questions as $i => $q) {
    if ((int) $q['id'] === $currentId) {
        $current = $q;
        $index   = $i + 1;
        break;
    }
}

$teamId = isset($_SESSION['ttx_team'][$run['id']]) ? (int) $_SESSION['ttx_team'][$run['id']] : null;
$mine   = ($teamId !== null && $current !== null)
    ? TtxService::teamAnswer((int) $run['id'], $teamId, (int) $current['id'])
    : null;

$revealed = $run['phase'] === 'revealed';

$payload = [
    'ok'      => true,
    'live'    => true,
    'run'     => (int) $run['id'],
    'phase'   => $run['phase'],
    'status'  => $run['status'],
    'index'   => $index,
    'total'   => count($questions),
    'team'    => $teamId,
    'answered' => $mine !== null,
];

if ($current !== null) {
    $payload['question'] = [
        'id'           => (int) $current['id'],
        'qtype'        => $current['qtype'],
        'prompt'       => $current['prompt'],
        'pick_count'   => (int) $current['pick_count'],
        'inject_title' => $current['inject_title'],
        'inject_body'  => $current['inject_body'],
        'reveal_html'  => $revealed ? $current['reveal_html'] : null,
        'options'      => array_map(
            static fn ($o) => [
                'id'        => (int) $o['id'],
                'label'     => $o['label'],
                // Withheld until the reveal, or the answer key is in the response.
                'tier'      => $revealed ? $o['tier'] : null,
                'rationale' => $revealed ? $o['rationale'] : null,
            ],
            $current['options']
        ),
    ];

    $payload['selected'] = ($mine !== null && ($mine['selected_option_ids'] ?? null) !== null)
        ? array_map('intval', explode(',', (string) $mine['selected_option_ids']))
        : [];
    $payload['text'] = $mine['answer_text'] ?? '';

    // The room's answers, only after the reveal.
    if ($revealed) {
        $payload['tally'] = TtxService::tally((int) $run['id'], (int) $current['id']);
    }
}

echo json_encode($payload);
