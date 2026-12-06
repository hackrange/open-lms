<?php
/**
 * Assessment lesson body: decides between the take form, the result, or a
 * manager summary. Expects $lesson, $content, $course, $canManage.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AssessmentService;

$uid       = (int) currentUser()['id'];
$lessonId  = (int) $lesson['id'];
$questions = AssessmentService::listQuestions($lessonId);

// Retakes are allowed after passing while attempts remain; highest score counts.
$alreadyPassed = in_array((string) $lesson['lesson_type'], ['quiz', 'exam'], true)
    && AssessmentService::hasPassed($lesson, $uid);
$passedLabel = (string) $lesson['lesson_type'] === 'exam' ? 'exam' : 'quiz';

if ($canManage) {
    echo '<p class="muted">' . e((string) count($questions)) . ' question'
       . (count($questions) === 1 ? '' : 's') . '.</p>';
    echo '<p><a class="btn btn-secondary" href="/lessons/gradebook.php?c=' . e($lessonToken) . '">'
       . '<i class="bi bi-table"></i> Gradebook</a> '
       . '<a class="btn btn-secondary" href="/lessons/assessment-edit.php?c=' . e($lessonToken) . '">'
       . '<i class="bi bi-pencil"></i> Edit questions</a></p>';
    return;
}

if ($questions === []) {
    echo '<div class="alert alert-info">This lesson has no questions yet.</div>';
    return;
}

// A refused submission leaves one message and the typed answers to restore.
$retryAnswers = null;
if (isset($_SESSION['assess_notice'][$lessonId]) && !\Lms\Impersonation::isReadOnly()) {
    $refused = (array) $_SESSION['assess_notice'][$lessonId];
    unset($_SESSION['assess_notice'][$lessonId]);
    if (($refused['error'] ?? '') !== '') {
        echo '<div class="alert alert-error">' . e((string) $refused['error']) . '</div>';
    }
    if (!empty($refused['q']) && is_array($refused['q'])) {
        $retryAnswers = $refused['q'];
    }
}

// Timed exams: server-side clock via an in-progress attempt, auto-submit at the deadline.
if (AssessmentService::timeLimitMinutes($lesson) > 0) {
    // An instructor viewing as the student must not touch the student's clock:
    // loading this page can submit an expired attempt in their name.
    if (\Lms\Impersonation::isReadOnly()) {
        echo '<div class="alert alert-info">A timed exam is not shown while you are viewing as a student.</div>';
        return;
    }
    $active = AssessmentService::currentInProgress($lessonId, $uid);

    if ($active !== null) {
        $deadlineTs = AssessmentService::attemptDeadline($lesson, $active);
        if ($deadlineTs !== null && time() >= $deadlineTs) {
            // Time is up: grade the answers saved so far, then show the result.
            AssessmentService::finalizeFromDraft($lesson, $uid, (int) $course['id'], (int) $active['id']);
            $sub = AssessmentService::latestSubmission($lessonId, $uid);
            require APP_ROOT . '/includes/partials/assessment-result.php';
            echo '<div class="alert alert-error">Your time expired, so the exam was submitted automatically.</div>';
            return;
        }
        // Open attempt with time remaining: show the timed form.
        $activeSubmissionId = (int) $active['id'];
        $questions = AssessmentService::questionsForAttempt($lesson, $uid, (int) $active['attempt_no']);
        require APP_ROOT . '/includes/partials/assessment-form.php';
        return;
    }

    // No open attempt: highest score, the start button, then prior questions collapsed.
    $sub = AssessmentService::latestSubmission($lessonId, $uid);
    if ($sub !== null) {
        $resultMode = 'score';
        require APP_ROOT . '/includes/partials/assessment-result.php';
        $resultMode = 'full';
    }
    if (AssessmentService::canAttempt($lesson, $uid)) {
        if ($alreadyPassed) {
            echo '<p class="muted"><i class="bi bi-check2-circle" style="color:var(--success);"></i> You have already passed this exam. You may retake it to try for a higher score; only your highest score counts.</p>';
        }
        $minutes = AssessmentService::timeLimitMinutes($lesson);
        echo '<div class="alert alert-info">This is a timed exam. Once you begin you have <strong>'
           . e((string) $minutes) . ' minute' . ($minutes === 1 ? '' : 's')
           . '</strong>; it submits automatically when time runs out.</div>';
        echo '<form method="post" action="/lessons/assessment-submit.php?c=' . e($lessonToken) . '">'
           . csrfField()
           . '<input type="hidden" name="action" value="start_timed">'
           . '<button class="btn" type="submit"><i class="bi bi-hourglass-split"></i> Start exam</button>'
           . '</form>';
    } elseif ($sub === null) {
        echo '<div class="alert alert-info">No attempts remaining.</div>';
    }
    if ($sub !== null) {
        $resultMode      = 'review';
        $reviewCollapsed = true;
        require APP_ROOT . '/includes/partials/assessment-result.php';
        $resultMode      = 'full';
        $reviewCollapsed = false;
    }
    return;
}

// Standard (untimed) flow.
$sub        = AssessmentService::latestSubmission($lessonId, $uid);
$canAttempt = AssessmentService::canAttempt($lesson, $uid);
// A learner explicitly begins a clean attempt with the "New attempt" button.
$startNew   = ($_GET['attempt'] ?? '') === 'new' && $canAttempt;

// A fresh attempt shows only its own questions, never the prior ones.
if ($sub === null || $startNew) {
    if ($sub !== null) {
        echo '<p class="muted"><a href="' . e(lessonUrl($lesson)) . '">'
           . '<i class="bi bi-arrow-left"></i> Back to results</a></p>';
        echo '<h3>New attempt</h3>';
    }
    // Present this attempt's question-bank subset (all questions when not a bank).
    $questions = AssessmentService::questionsForAttempt($lesson, $uid, AssessmentService::attemptsUsed($lessonId, $uid) + 1);
    require APP_ROOT . '/includes/partials/assessment-form.php';
    return;
}

// Past attempt: highest score, the New attempt button, then a collapsed review.
$resultMode = 'score';
require APP_ROOT . '/includes/partials/assessment-result.php';

if ($canAttempt) {
    if ($alreadyPassed) {
        echo '<p class="muted"><i class="bi bi-check2-circle" style="color:var(--success);"></i> You have already passed this '
           . e($passedLabel) . '. You may retake it to try for a higher score; only your highest score counts.</p>';
    }
    echo '<p><a class="btn" href="' . e(lessonUrl($lesson, '&attempt=new')) . '">'
       . '<i class="bi bi-arrow-repeat"></i> New attempt</a></p>';
} else {
    echo '<p class="muted">No attempts remaining.</p>';
}

$resultMode      = 'review';
$reviewCollapsed = true;
require APP_ROOT . '/includes/partials/assessment-result.php';
$resultMode      = 'full';
$reviewCollapsed = false;
