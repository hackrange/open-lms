<?php
/**
 * Student groups: POST handling for every tab of the group editor. Produces
 * $error / $notice for the page.
 *
 * Author: Tim Rice
 *
 * Authorization is checked here per action: reshaping a group needs
 * user.manage; messaging and meetings need canInstruct() on that group id.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\GroupService;
use Lms\ChapterService;
use Lms\DripService;
use Lms\ChatService;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return;
}

Security::requireCsrf();

/** Look up a user by username or email. */
$findUser = static function (string $needle): ?array {
    $needle = trim($needle);
    if ($needle === '') {
        return null;
    }
    $row = Database::run(
        'SELECT id, username FROM users WHERE username = ? OR email = ? LIMIT 1',
        [$needle, strtolower($needle)]
    )->fetch();
    return $row ?: null;
};

$action = (string) ($_POST['action'] ?? '');
$gid    = (int) ($_POST['group_id'] ?? 0);

/** Actions that reshape the group. Group administrators only. */
$adminActions = [
    'create_group', 'update_group', 'delete_group',
    'add_member', 'remove_member',
    'add_instructor', 'remove_instructor',
    'assign_course', 'unassign_course',
    'drip_set', 'drip_clear', 'drip_shift', 'drip_jump', 'set_unlocks', 'set_locks',
    'chat_save', 'chat_remove',
];
/** Actions a class instructor may take on a group they are assigned to. */
$instructorActions = ['message_group', 'update_meeting'];

if (in_array($action, $adminActions, true) && !$canAdminGroups) {
    http_response_code(403);
    exit('You do not have permission to change student groups.');
}
if (in_array($action, $instructorActions, true) && !GroupService::canInstruct($actorId, $gid)) {
    http_response_code(403);
    exit('You do not have permission to act on that student group.');
}

if ($action === 'create_group') {
    $r = GroupService::create($actorId, (string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''));
    $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
} elseif ($action === 'update_group' && $gid > 0) {
    $r = GroupService::update($actorId, $gid, (string) ($_POST['name'] ?? ''), (string) ($_POST['description'] ?? ''));
    $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
} elseif ($action === 'update_meeting' && $gid > 0) {
    $days = array_map('strval', (array) ($_POST['meeting_days'] ?? []));
    $r = GroupService::setMeeting(
        $actorId,
        $gid,
        (string) ($_POST['meeting_url'] ?? ''),
        $days,
        (string) ($_POST['meeting_time'] ?? '')
    );
    $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
} elseif ($action === 'delete_group' && $gid > 0) {
    GroupService::delete($actorId, $gid);
    redirect('/admin/groups.php');
} elseif ($action === 'add_member' && $gid > 0) {
    $target = $findUser((string) ($_POST['identifier'] ?? ''));
    if ($target) {
        GroupService::addMember($actorId, $gid, (int) $target['id']);
        $notice = 'Added ' . $target['username'] . ' to the group.';
    } else {
        $error = 'No user found with that username or email.';
    }
} elseif ($action === 'remove_member' && $gid > 0) {
    GroupService::removeMember($actorId, $gid, (int) ($_POST['user_id'] ?? 0));
    $notice = 'Member removed.';
} elseif ($action === 'add_instructor' && $gid > 0) {
    $target = $findUser((string) ($_POST['identifier'] ?? ''));
    if ($target === null) {
        $error = 'No user found with that username or email.';
    } else {
        $targetId = (int) $target['id'];
        GroupService::addInstructor($actorId, $gid, $targetId);
        // The assignment does nothing without the role that carries group.instruct.
        $notice = Acl::hasPermission($targetId, 'group.instruct')
            ? $target['username'] . ' is now a class instructor for this group.'
            : $target['username'] . ' was added, but cannot use it yet. Give them the'
                . ' Class Instructor role on the Users page first.';
    }
} elseif ($action === 'remove_instructor' && $gid > 0) {
    GroupService::removeInstructor($actorId, $gid, (int) ($_POST['user_id'] ?? 0));
    $notice = 'Class instructor removed.';
} elseif ($action === 'assign_course' && $gid > 0) {
    $cid = (int) ($_POST['course_id'] ?? 0);
    if ($cid > 0) {
        GroupService::assignToCourse($actorId, $cid, $gid);
        $notice = 'Group assigned to the course.';
    }
} elseif ($action === 'unassign_course' && $gid > 0) {
    GroupService::unassignFromCourse($actorId, (int) ($_POST['course_id'] ?? 0), $gid);
    $notice = 'Course assignment removed.';
} elseif (in_array($action, ['drip_set', 'drip_clear', 'drip_shift', 'drip_jump', 'set_unlocks', 'set_locks'], true) && $gid > 0) {
    $cid = (int) ($_POST['course_id'] ?? 0);
    // Only a course this group actually holds can be rescheduled (anti-IDOR).
    $holdsCourse = in_array(
        $cid,
        array_map(static fn ($c) => (int) $c['id'], GroupService::listGroupCourses($gid)),
        true
    );
    if (!$holdsCourse) {
        $error = 'That course is not assigned to this group.';
    } elseif ($action === 'drip_clear') {
        GroupService::setCourseDripStart($actorId, $cid, $gid, null);
        $notice = 'Class start date cleared. Members follow their own enrollment dates again.';
    } elseif ($action === 'drip_set') {
        $utc = dbDateTime((string) ($_POST['drip_start_at'] ?? ''));
        if ($utc === null) {
            $error = 'Enter a valid class start date.';
        } else {
            GroupService::setCourseDripStart($actorId, $cid, $gid, $utc);
            $notice = 'Class start date saved.';
        }
    } elseif ($action === 'drip_shift') {
        // Negative days fast-forward the class; positive days hold it back.
        $days = max(-365, min(365, (int) ($_POST['days'] ?? 0)));
        $when = $days !== 0 ? GroupService::shiftCourseDripStart($actorId, $cid, $gid, $days) : null;
        $notice = $when !== null
            ? ($days < 0 ? 'Class fast-forwarded. ' : 'Class held back. ') . 'Start date is now '
                . fmtDateTime($when, 'M j, Y') . '.'
            : 'Could not move the schedule.';
    } elseif ($action === 'set_unlocks') {
        $chapterIds = array_map('intval', (array) ($_POST['chapters'] ?? []));
        GroupService::setUnlockedChapters($actorId, $gid, $cid, $chapterIds);
        $notice = $chapterIds === []
            ? 'Manual chapter unlocks cleared for this course.'
            : 'Manual chapter unlocks saved. Those chapters are open to every member now.';
    } elseif ($action === 'set_locks') {
        $chapterIds = array_map('intval', (array) ($_POST['chapters'] ?? []));
        GroupService::setLockedChapters($actorId, $gid, $cid, $chapterIds);
        $notice = $chapterIds === []
            ? 'Manual chapter locks cleared for this course.'
            : 'Manual chapter locks saved. Those chapters are shut for every member now.';
    } elseif ($action === 'drip_jump') {
        $chapter = ChapterService::getById((int) ($_POST['chapter_id'] ?? 0));
        if ($chapter === null || (int) $chapter['course_id'] !== $cid) {
            $error = 'That chapter is not part of this course.';
        } else {
            // Start the clock far enough back that this chapter opens now.
            GroupService::setCourseDripStart($actorId, $cid, $gid, DripService::startDateToOpen($chapter));
            $notice = 'Class moved to "' . $chapter['title'] . '". Everything up to it is open.';
        }
    }
} elseif ($action === 'chat_save' && $gid > 0) {
    $r = ChatService::createForGroup($actorId, $gid, (string) ($_POST['channel_name'] ?? ''), (string) ($_POST['channel_description'] ?? ''));
    $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
} elseif ($action === 'chat_remove' && $gid > 0) {
    ChatService::removeForGroup($actorId, $gid);
    $notice = 'Channel removed. It is archived in chat within a minute, with its history kept.';
} elseif ($action === 'message_group' && $gid > 0 && !GroupService::allowMessage($actorId)) {
    $error = GroupService::MESSAGE_LIMIT_ERROR;
} elseif ($action === 'message_group' && $gid > 0) {
    // Recipients are limited to this group's roster.
    $msgAllowedGroups = [$gid];
    $msgAllowedUsers  = array_map(static fn ($m) => (int) $m['user_id'], GroupService::listMembers($gid));
    $msgActorId       = $actorId;
    require __DIR__ . '/../message-handle.php';
    $msgResult['status'] === 'ok' ? $notice = $msgResult['message'] : $error = $msgResult['message'];
}
