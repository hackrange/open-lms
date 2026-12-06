<?php
/**
 * Scheduled Meeting tab: the group's instructor-led meeting link, day(s) and
 * time. Expects $editId, $editing and $formUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupService;

$mtgDays    = array_filter(explode(',', (string) ($editing['meeting_days'] ?? '')));
$mtgTime    = (string) ($editing['meeting_time'] ?? '');
$mtgTimeVal = $mtgTime !== '' ? substr($mtgTime, 0, 5) : ''; // HH:MM for <input type=time>
?>

<div class="card">
    <h3><i class="bi bi-calendar-event"></i> Scheduled meeting</h3>
    <p class="muted">An instructor-led meeting link for this group. When set, members see a "Scheduled Meeting" link in their Learning menu with the day(s) and time. Leave the link blank to remove it.</p>
    <form method="post" action="<?= e($formUrl) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_meeting">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <div class="form-group"><label for="meeting_url">Meeting link</label>
            <input class="form-control" type="url" id="meeting_url" name="meeting_url"
                   placeholder="https://teams.microsoft.com/l/meetup-join/..."
                   value="<?= e((string) ($editing['meeting_url'] ?? '')) ?>"></div>
        <div class="form-group">
            <label>Day(s)</label>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <?php foreach (GroupService::MEETING_DAYS as $code => $full): ?>
                    <label title="<?= e($full) ?>" style="display:inline-flex; flex-direction:column; align-items:center; font-weight:600; cursor:pointer; width:34px;">
                        <span><?= e(strtoupper($code[0])) ?></span>
                        <input type="checkbox" name="meeting_days[]" value="<?= e($code) ?>" <?= in_array($code, $mtgDays, true) ? 'checked' : '' ?>>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="form-group" style="max-width:220px;"><label for="meeting_time">Time (US Eastern)</label>
            <input class="form-control" type="time" id="meeting_time" name="meeting_time" value="<?= e($mtgTimeVal) ?>"></div>
        <button class="btn" type="submit">Save meeting</button>
    </form>
</div>
