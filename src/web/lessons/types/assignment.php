<?php
/**
 * Assignment lesson renderer. Delegates to the shared assessment body.
 * Expects $lesson, $content, $course, $canManage.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

require APP_ROOT . '/includes/partials/assessment-body.php';
