<?php
/**
 * SCIM 2.0 entry point. Reached at /scim/v2/... (rewritten here) and dispatches
 * to the SCIM service. Token authenticated, not session or CSRF protected.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\ScimService;

ScimService::handle();
