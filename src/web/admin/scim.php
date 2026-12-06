<?php
/**
 * Legacy path. SCIM now lives on the Integrations page as a tab.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

redirect('/admin/integrations.php?tab=scim');
