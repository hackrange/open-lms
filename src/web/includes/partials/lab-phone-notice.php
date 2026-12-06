<?php
/**
 * Inline notice shown in place of a lab launch button on a phone.
 *
 * Author: Tim Rice
 *
 * Display only; the launch is refused server side. See Lms\Device.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    return;
}
?>
<div class="alert alert-info">
    <i class="bi bi-laptop"></i>
    Live labs need a keyboard and a full screen, so they do not run on a phone.
    Open this lesson on a computer to start the lab.
</div>
