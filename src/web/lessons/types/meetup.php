<?php
/**
 * Meetup lesson renderer: a scheduled live session (Zoom, Teams, Google Meet, or
 * other) with a join link. Expects $lesson, $content, $course, $canManage.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$providers = ['zoom' => 'Zoom', 'teams' => 'Microsoft Teams', 'google' => 'Google Meet', 'other' => 'Live session'];
$provider  = (string) ($content['provider'] ?? 'other');
$label     = $providers[$provider] ?? 'Live session';
$joinUrl   = (string) ($content['join_url'] ?? '');
$startRaw  = (string) ($content['start_time'] ?? '');
$duration  = (int) ($content['duration_minutes'] ?? 0);
$passcode  = (string) ($content['passcode'] ?? '');
$notes     = (string) ($content['instructions'] ?? '');

$startTs = $startRaw !== '' ? strtotime($startRaw) : false;
$endTs   = ($startTs !== false && $duration > 0) ? $startTs + $duration * 60 : false;
$now     = time();

$state = '';
if ($startTs !== false) {
    if ($now < $startTs) {
        $state = 'Starts ' . date('F j, Y \a\t g:i A', $startTs);
    } elseif ($endTs === false || $now <= $endTs) {
        $state = 'In progress now';
    } else {
        $state = 'Ended ' . date('F j, Y', $endTs);
    }
}
$isLive = $startTs !== false && $now >= $startTs && ($endTs === false || $now <= $endTs);
?>

<h2 style="margin-top:0;"><i class="bi bi-camera-video"></i> <?= e((string) $lesson['title']) ?></h2>
<p class="muted"><?= e($label) ?><?= $state !== '' ? ' &middot; ' . e($state) : '' ?></p>

<?php if ($isLive): ?>
    <div class="alert alert-success"><i class="bi bi-broadcast"></i> This session is live now.</div>
<?php endif; ?>

<?php if ($notes !== ''): ?>
    <div style="margin:12px 0;"><?= nl2br(e($notes)) ?></div>
<?php endif; ?>

<table class="table" style="max-width:520px; margin:12px 0;">
    <?php if ($startTs !== false): ?>
        <tr><td class="muted">When</td><td><?= e(date('F j, Y \a\t g:i A', $startTs)) ?><?= $duration > 0 ? ' (' . e((string) $duration) . ' min)' : '' ?></td></tr>
    <?php endif; ?>
    <tr><td class="muted">Platform</td><td><?= e($label) ?></td></tr>
    <?php if ($passcode !== ''): ?>
        <tr><td class="muted">Passcode</td><td><code><?= e($passcode) ?></code></td></tr>
    <?php endif; ?>
</table>

<?php if ($joinUrl !== '' && filter_var($joinUrl, FILTER_VALIDATE_URL)): ?>
    <a class="btn" href="<?= e($joinUrl) ?>" target="_blank" rel="noopener noreferrer">
        <i class="bi bi-box-arrow-up-right"></i> Join meeting
    </a>
<?php elseif ($canManage): ?>
    <div class="alert alert-info">Add a join URL in the lesson editor so learners can join.</div>
<?php else: ?>
    <div class="alert alert-info">A join link has not been posted yet. Check back closer to the start time.</div>
<?php endif; ?>
