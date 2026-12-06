<?php
/**
 * Load a TTX scenario directory into the database, idempotently.
 *
 * Usage, inside the lms container:
 *   php load_ttx.php <slug> [--db=lms] [--dry-run]
 *
 * Injects and questions are upserted by position, never deleted and rebuilt:
 * ttx_answers cascades from ttx_questions, so their ids must survive a reload.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// Bootstrap. Falls back to its own setup when /tmp/cli_boot.php is absent,
// as in a fresh container.
if (is_file('/tmp/cli_boot.php')) {
    require '/tmp/cli_boot.php';
} else {
    define('APP_ROOT', '/var/www/html');

    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }

    spl_autoload_register(static function (string $class): void {
        if (!str_starts_with($class, 'Lms\\')) {
            return;
        }
        $file = APP_ROOT . '/includes/classes/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });

    \Lms\Config::load(APP_ROOT . '/config/config.php');
}

use Lms\Database;

$args   = array_slice($argv, 1);
$slug   = null;
$dryRun = false;

foreach ($args as $a) {
    if ($a === '--dry-run') {
        $dryRun = true;
    } elseif (!str_starts_with($a, '--')) {
        $slug = $a;
    }
}

if ($slug === null) {
    fwrite(STDERR, "Usage: php load_ttx.php <slug> [--dry-run]\n");
    exit(1);
}

$dir  = __DIR__ . '/../scenarios/' . $slug;
$file = $dir . '/scenario.json';

if (!is_file($file)) {
    fwrite(STDERR, "No scenario.json at {$file}\n");
    exit(1);
}

// Validate first. Required as a library because exec() is disabled.
require_once __DIR__ . '/validate_ttx.php';

$result = ttxValidate($dir);
foreach ($result['warnings'] as $w) {
    echo "WARN  {$w}\n";
}
if ($result['errors'] !== []) {
    foreach ($result['errors'] as $e) {
        fwrite(STDERR, "ERROR {$e}\n");
    }
    fwrite(STDERR, "Validation failed, nothing was loaded.\n");
    exit(1);
}
echo "Validation passed.\n";

$data = json_decode((string) file_get_contents($file), true);

$briefing    = (string) file_get_contents($dir . '/' . $data['briefing_file']);
$facilitator = isset($data['facilitator_file']) && is_file($dir . '/' . $data['facilitator_file'])
    ? (string) file_get_contents($dir . '/' . $data['facilitator_file'])
    : '';
$closing = isset($data['closing_file']) && is_file($dir . '/' . $data['closing_file'])
    ? (string) file_get_contents($dir . '/' . $data['closing_file'])
    : null;

$domains = is_array($data['domains'] ?? null)
    ? implode(',', $data['domains'])
    : (string) ($data['domains'] ?? '');

if ($dryRun) {
    echo "DRY RUN, nothing will be written.\n";
}

function maybe(string $sql, array $params, bool $dryRun): void
{
    if ($dryRun) {
        return;
    }
    Database::run($sql, $params);
}

// --- scenario -------------------------------------------------------------

$row = Database::run('SELECT id FROM ttx_scenarios WHERE slug = ? LIMIT 1', [$slug])->fetch();

$scenarioFields = [
    $data['title'],
    $data['summary'],
    $data['difficulty'],
    (int) $data['min_week'],
    (int) $data['duration_minutes'],
    $data['format'],
    (int) ($data['team_size_min'] ?? 4),
    (int) ($data['team_size_max'] ?? 6),
    $domains,
    $briefing,
    $facilitator,
    $closing,
    $data['status'] ?? 'draft',
    $data['version'] ?? '1.0',
];

if ($row) {
    $scenarioId = (int) $row['id'];
    maybe(
        'UPDATE ttx_scenarios SET title=?, summary=?, difficulty=?, min_week=?,
                duration_minutes=?, format=?, team_size_min=?, team_size_max=?,
                domains=?, briefing_html=?, facilitator_md=?, closing_html=?,
                status=?, version=?
          WHERE id=?',
        array_merge($scenarioFields, [$scenarioId]),
        $dryRun
    );
    echo "scenario updated id={$scenarioId}\n";
} else {
    maybe(
        'INSERT INTO ttx_scenarios
            (slug, title, summary, difficulty, min_week, duration_minutes, format,
             team_size_min, team_size_max, domains, briefing_html, facilitator_md,
             closing_html, status, version)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        array_merge([$slug], $scenarioFields),
        $dryRun
    );
    $scenarioId = $dryRun ? 0 : (int) Database::pdo()->lastInsertId();
    echo "scenario created id={$scenarioId}\n";
}

if ($dryRun) {
    echo "Dry run complete. " . count($data['injects']) . " inject(s) would be written.\n";
    exit(0);
}

// --- injects, questions, options -----------------------------------------

$filePositions = [];

foreach ($data['injects'] as $inject) {
    $pos = (int) $inject['position'];
    $filePositions[] = $pos;

    $hints = isset($inject['hint_ladder'])
        ? json_encode($inject['hint_ladder'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        : null;

    $existing = Database::run(
        'SELECT id FROM ttx_injects WHERE scenario_id=? AND position=? LIMIT 1',
        [$scenarioId, $pos]
    )->fetch();

    if ($existing) {
        $injectId = (int) $existing['id'];
        Database::run(
            'UPDATE ttx_injects SET title=?, body_html=?, facilitator_notes=?, hint_ladder=? WHERE id=?',
            [$inject['title'], $inject['body_html'], $inject['facilitator_notes'] ?? null, $hints, $injectId]
        );
    } else {
        Database::run(
            'INSERT INTO ttx_injects (scenario_id, position, title, body_html, facilitator_notes, hint_ladder)
             VALUES (?,?,?,?,?,?)',
            [$scenarioId, $pos, $inject['title'], $inject['body_html'], $inject['facilitator_notes'] ?? null, $hints]
        );
        $injectId = (int) Database::pdo()->lastInsertId();
    }

    echo "  inject {$pos} id={$injectId}\n";

    $qPositions = [];

    foreach ($inject['questions'] ?? [] as $q) {
        $qpos = (int) $q['position'];
        $qPositions[] = $qpos;

        $existingQ = Database::run(
            'SELECT id FROM ttx_questions WHERE inject_id=? AND position=? LIMIT 1',
            [$injectId, $qpos]
        )->fetch();

        if ($existingQ) {
            $questionId = (int) $existingQ['id'];
            Database::run(
                'UPDATE ttx_questions SET qtype=?, prompt=?, pick_count=?, reveal_html=? WHERE id=?',
                [$q['qtype'], $q['prompt'], (int) $q['pick_count'], $q['reveal_html'] ?? null, $questionId]
            );
        } else {
            Database::run(
                'INSERT INTO ttx_questions (inject_id, position, qtype, prompt, pick_count, reveal_html)
                 VALUES (?,?,?,?,?,?)',
                [$injectId, $qpos, $q['qtype'], $q['prompt'], (int) $q['pick_count'], $q['reveal_html'] ?? null]
            );
            $questionId = (int) Database::pdo()->lastInsertId();
        }

        // Nothing references options by key, so replace them outright.
        Database::run('DELETE FROM ttx_options WHERE question_id=?', [$questionId]);
        foreach ($q['options'] ?? [] as $o) {
            Database::run(
                'INSERT INTO ttx_options (question_id, position, label, tier, rationale)
                 VALUES (?,?,?,?,?)',
                [$questionId, (int) $o['position'], $o['label'], $o['tier'], $o['rationale']]
            );
        }

        echo "    q{$qpos} id={$questionId} ({$q['qtype']}, " . count($q['options'] ?? []) . " options)\n";
    }

    // Questions removed from the file are deleted only when unanswered.
    $stale = Database::run(
        'SELECT q.id, q.position, COUNT(a.id) AS answers
           FROM ttx_questions q
           LEFT JOIN ttx_answers a ON a.question_id = q.id
          WHERE q.inject_id = ?
            AND q.position NOT IN (' . ($qPositions ? implode(',', array_map('intval', $qPositions)) : '0') . ')
          GROUP BY q.id, q.position',
        [$injectId]
    )->fetchAll();

    foreach ($stale as $s) {
        if ((int) $s['answers'] > 0) {
            echo "    KEPT stale q{$s['position']} id={$s['id']} because it holds {$s['answers']} answer(s)\n";
            continue;
        }
        Database::run('DELETE FROM ttx_questions WHERE id=?', [(int) $s['id']]);
        echo "    removed stale q{$s['position']} id={$s['id']}\n";
    }
}

// Injects removed from the file, same rule.
$staleInjects = Database::run(
    'SELECT i.id, i.position, COUNT(a.id) AS answers
       FROM ttx_injects i
       LEFT JOIN ttx_questions q ON q.inject_id = i.id
       LEFT JOIN ttx_answers a   ON a.question_id = q.id
      WHERE i.scenario_id = ?
        AND i.position NOT IN (' . ($filePositions ? implode(',', array_map('intval', $filePositions)) : '0') . ')
      GROUP BY i.id, i.position',
    [$scenarioId]
)->fetchAll();

foreach ($staleInjects as $s) {
    if ((int) $s['answers'] > 0) {
        echo "  KEPT stale inject {$s['position']} id={$s['id']} because it holds {$s['answers']} answer(s)\n";
        continue;
    }
    Database::run('DELETE FROM ttx_injects WHERE id=?', [(int) $s['id']]);
    echo "  removed stale inject {$s['position']} id={$s['id']}\n";
}

echo "DONE\n";
