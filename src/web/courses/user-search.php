<?php
/**
 * User typeahead for the course People page, as JSON. Course managers only,
 * so it is not an open user directory.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Database;

header('Content-Type: application/json');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!Acl::isAdmin($uid) && !Acl::hasPermission($uid, 'course.edit') && !Acl::hasPermission($uid, 'enrollment.manage')) {
    http_response_code(403);
    echo json_encode([]);
    return;
}

$q = trim((string) ($_GET['q'] ?? ''));
if (strlen($q) < 2) {
    echo json_encode([]);
    return;
}

// Optional role filter: 'instructor' narrows to users who can teach.
$role = (string) ($_GET['role'] ?? '');

$like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
$sql  = 'SELECT DISTINCT u.id, u.username, u.full_name, u.email
         FROM users u';
$params = [];
if ($role === 'instructor') {
    $sql .= ' JOIN user_acl_groups uag ON uag.user_id = u.id
              JOIN acl_groups g ON g.id = uag.group_id AND g.name IN ("instructor","admin")';
}
// An instructor sees only members of the groups they are assigned to.
if (!Acl::isAdmin($uid)) {
    $sql .= ' JOIN student_group_members sgm ON sgm.user_id = u.id
              JOIN student_group_instructors sgi ON sgi.group_id = sgm.group_id AND sgi.user_id = ?';
    $params[] = $uid;
}
$sql .= ' WHERE u.is_active = 1 AND (u.username LIKE ? OR u.email LIKE ? OR u.full_name LIKE ?)
          ORDER BY u.username LIMIT 10';
$params[] = $like;
$params[] = $like;
$params[] = $like;

$rows = Database::run($sql, $params)->fetchAll();

$out = [];
foreach ($rows as $r) {
    $label = $r['full_name'] ? ($r['full_name'] . ' (' . $r['username'] . ')') : $r['username'];
    $out[] = [
        'username' => $r['username'],
        'label'    => $label . ' - ' . $r['email'],
    ];
}
echo json_encode($out);
