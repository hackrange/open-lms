<?php
/**
 * Typeahead source for the report audience filter. Returns users and student
 * groups matching a query, as JSON, scoped to what the caller may report on.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\ReportAudience;

header('Content-Type: application/json');

$actor = Acl::requirePermission('report.view');
$scope = CourseService::reportScope((int) $actor['id']);

$q = (string) ($_GET['q'] ?? '');
echo json_encode(ReportAudience::search($q, $scope));
