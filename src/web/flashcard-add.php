<?php
/**
 * Save a glossary term as a flashcard for the signed-in learner. Called by
 * the lesson definition dialog (JSON) and the plain glossary page form.
 *
 * The CSRF token is validated without being consumed, because one lesson
 * page can save several terms in a row.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\FlashcardService;
use Lms\GlossaryService;
use Lms\Security;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

/** Answer in the format the caller asked for, then stop. */
$respond = static function (bool $ok, string $message, string $back) use ($wantsJson): never {
    if ($wantsJson) {
        header('Content-Type: application/json');
        if (!$ok) {
            http_response_code(400);
        }
        echo json_encode(['ok' => $ok, 'message' => $message]);
        exit;
    }
    redirect($back !== '' ? $back : '/flashcards.php');
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(false, 'Nothing to do.', '/flashcards.php');
}
Security::requireCsrf(false);

$course = CourseService::getByPublicId((string) ($_POST['c'] ?? ''));
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    $respond(false, 'That course is not available to you.', '/flashcards.php');
}

$courseId = (int) $course['id'];
$entry    = GlossaryService::getById($courseId, (int) ($_POST['glossary_id'] ?? 0));
if ($entry === null) {
    $respond(false, 'That term is no longer in the glossary.',
        '/courses/glossary.php?c=' . CourseService::publicId($course));
}

$created = FlashcardService::add($uid, $courseId, (int) $entry['id']);

$respond(
    true,
    $created ? 'Saved to your flashcards.' : 'That term is already in your flashcards.',
    '/courses/glossary.php?c=' . CourseService::publicId($course)
        . '&saved=' . rawurlencode(GlossaryService::slug((string) $entry['term']))
        . '#g-' . GlossaryService::slug((string) $entry['term'])
);
