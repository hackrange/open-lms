<?php
/**
 * Live state of a tabletop run, for the instructor console.
 *
 * Polled every couple of seconds, so keep it cheap. Rationales and reveal
 * text ride along to save a second round trip.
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

$run = TtxService::run((int) ($_GET['run'] ?? 0));
if ($run === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Run not found.']);
    exit;
}
if (!TtxService::canControl($uid, (int) $run['group_id'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden.']);
    exit;
}

$questions = TtxService::questions((int) $run['scenario_id']);
$currentId = (int) ($run['current_question_id'] ?? 0);

$current  = null;
$index    = 0;
foreach ($questions as $i => $q) {
    if ((int) $q['id'] === $currentId) {
        $current = $q;
        $index   = $i + 1;
        break;
    }
}

$payload = [
    'ok'      => true,
    'status'  => $run['status'],
    'phase'   => $run['phase'],
    'index'   => $index,
    'total'   => count($questions),
    'teams'   => array_values(array_map(
        static fn ($t) => ['id' => (int) $t['id'], 'label' => $t['label']],
        TtxService::teams((int) $run['id'])
    )),
];

if ($current !== null) {
    $payload['question'] = [
        'id'            => (int) $current['id'],
        'qtype'         => $current['qtype'],
        'prompt'        => $current['prompt'],
        'pick_count'    => (int) $current['pick_count'],
        'inject_title'  => $current['inject_title'],
        'inject_body'   => $current['inject_body'],
        'hint_ladder'   => $current['hint_ladder'] !== null
            ? json_decode((string) $current['hint_ladder'], true)
            : [],
        // Only sent once the question is locked, so the console cannot leak the answer.
        'reveal_html'   => $run['phase'] === 'revealed' ? $current['reveal_html'] : null,
        'options'       => array_map(
            static fn ($o) => [
                'id'        => (int) $o['id'],
                'label'     => $o['label'],
                'tier'      => $run['phase'] === 'revealed' ? $o['tier'] : null,
                'rationale' => $run['phase'] === 'revealed' ? $o['rationale'] : null,
            ],
            $current['options']
        ),
    ];
    $payload['tally'] = TtxService::tally((int) $run['id'], (int) $current['id']);
}

if ($run['status'] === 'closed') {
    $payload['tiers'] = TtxService::tierProfile((int) $run['id']);
}

echo json_encode($payload);
