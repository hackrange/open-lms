<?php
/**
 * Save the cohort leaderboard settings (General Settings, action =
 * save_leaderboard). Sets $error or $success for the caller.
 *
 * Author: Tim Rice
 *
 * The caller (admin/settings.php) has already required an administrator and
 * validated the CSRF token; the token is single-use, so do not re-check here.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\LeaderboardService;
use Lms\Settings;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (string) ($_POST['action'] ?? '') !== 'save_leaderboard') {
    return;
}

$lbWeights = [
    'leaderboard.weight_tests' => (int) ($_POST['weight_tests'] ?? 0),
    'leaderboard.weight_labs'  => (int) ($_POST['weight_labs'] ?? 0),
    'leaderboard.weight_time'  => (int) ($_POST['weight_time'] ?? 0),
];
$lbTargets = [
    'leaderboard.target_tests' => (int) ($_POST['target_tests'] ?? 0),
    'leaderboard.target_labs'  => (int) ($_POST['target_labs'] ?? 0),
    'leaderboard.target_hours' => (int) ($_POST['target_hours'] ?? 0),
    'leaderboard.window_days'  => (int) ($_POST['window_days'] ?? 0),
    'leaderboard.leaders'      => (int) ($_POST['leaders'] ?? 0),
];

$lbTotal = array_sum($lbWeights);
if ($lbTotal !== LeaderboardService::MAX_SCORE) {
    $error = 'The three leaderboard weights must add up to ' . LeaderboardService::MAX_SCORE
           . '. They currently total ' . $lbTotal . '.';
} elseif (min($lbTargets) < 1) {
    $error = 'Leaderboard targets, the scoring window, and the number of leaders must all be at least 1.';
} else {
    foreach ($lbWeights + $lbTargets as $lbKey => $lbValue) {
        Settings::set($lbKey, (string) $lbValue);
    }
    Settings::set('leaderboard.enabled', empty($_POST['enabled']) ? '0' : '1');
    $success = 'Leaderboard settings saved.';
}
