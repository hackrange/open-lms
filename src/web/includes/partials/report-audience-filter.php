<?php
/**
 * Report audience filter: a type-ahead that limits a report to a single user or
 * a student group. Shared by reports.php (Engagement) and analytics.php (Course
 * analytics).
 *
 * Expected variables set by the including page:
 *   string            $formAction     target URL (e.g. /admin/reports.php)
 *   array<string,mixed> $hiddenParams  other GET params to preserve (days, etc.)
 *   ?string           $audienceType   'user' | 'group' | null (current selection)
 *   int               $audienceId     current selection id (0 when none)
 *   ?string           $audienceLabel  human label for the active filter, or null
 *
 * Author: Tim Rice
 */

if (!defined('APP_ROOT')) {
    exit;
}

$hiddenParams = $hiddenParams ?? [];
$clearUrl = $formAction . ($hiddenParams === [] ? '' : '?' . http_build_query($hiddenParams));
?>
<div class="card" style="margin-bottom:18px;">
    <form method="get" action="<?= e($formAction) ?>" class="report-audience" style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
        <?php foreach ($hiddenParams as $k => $v): ?>
            <input type="hidden" name="<?= e((string) $k) ?>" value="<?= e((string) $v) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="atype" value="<?= e((string) ($audienceType ?? '')) ?>">
        <input type="hidden" name="aid" value="<?= e((string) ($audienceId ?? 0)) ?>">
        <div style="flex:1 1 280px; min-width:240px;">
            <label for="report-audience-input" class="muted" style="display:block; font-size:0.85rem; margin-bottom:4px;">
                <i class="bi bi-search"></i> Filter by user or student group
            </label>
            <input type="text" id="report-audience-input" class="form-control" data-report-audience
                   placeholder="Type a name or group..." autocomplete="off"
                   value="<?= e((string) ($audienceLabel ?? '')) ?>">
        </div>
        <?php if (($audienceLabel ?? null) !== null): ?>
            <a class="btn btn-secondary" href="<?= e($clearUrl) ?>"><i class="bi bi-x-lg"></i> Clear</a>
        <?php endif; ?>
    </form>
    <?php if (($audienceLabel ?? null) !== null): ?>
        <p class="muted" style="margin:10px 0 0;">
            Showing results for <strong><?= e($audienceLabel) ?></strong>.
        </p>
    <?php endif; ?>
</div>
<script src="<?= e(asset('/assets/js/report-audience.js')) ?>"></script>
