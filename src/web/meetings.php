<?php
/**
 * Scheduled instructor-led meetings for the signed-in user, by student group,
 * with day(s) and time (US Eastern) linking to the meeting.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GroupService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$meetings = GroupService::listUserMeetings($uid);

$pageTitle   = 'Scheduled Meetings';
$currentPage = 'meetings';
require __DIR__ . '/includes/layout/header.php';

/** Format a stored HH:MM:SS time as "7:30 PM"; empty string if unset. */
$fmtTime = static function (?string $t): string {
    $t = (string) $t;
    if ($t === '') {
        return '';
    }
    $ts = strtotime($t);
    return $ts === false ? '' : date('g:i A', $ts);
};
?>

<?php if ($meetings === []): ?>
    <div class="alert alert-info">You have no scheduled meetings right now.</div>
<?php else: ?>
    <?php foreach ($meetings as $mtg): ?>
        <?php
            $url   = (string) $mtg['meeting_url'];
            $time  = $fmtTime($mtg['meeting_time'] ?? '');
            $days  = array_filter(explode(',', (string) ($mtg['meeting_days'] ?? '')));
            $lines = [];
            foreach ($days as $code) {
                if (isset(GroupService::MEETING_DAYS[$code])) {
                    $label = GroupService::MEETING_DAYS[$code];
                    if ($time !== '') {
                        $label .= ' ' . $time . ' Eastern';
                    }
                    $lines[] = $label;
                }
            }
            if ($lines === []) {
                // No days chosen: still offer a single join link.
                $lines[] = $time !== '' ? ($time . ' Eastern') : 'Join meeting';
            }
        ?>
        <div class="card" style="margin-bottom:18px;">
            <h3 style="margin-top:0;"><i class="bi bi-people"></i> <?= e((string) $mtg['name']) ?></h3>
            <ul style="list-style:none; margin:0; padding:0;">
                <?php foreach ($lines as $line): ?>
                    <li style="margin:6px 0;">
                        <a class="btn btn-secondary btn-sm" href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer">
                            <i class="bi bi-camera-video"></i> <?= e($line) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
