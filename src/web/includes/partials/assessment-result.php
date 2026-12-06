<?php
/**
 * Assessment result view. Expects $lesson, $content, $sub.
 *
 * $resultMode: 'full' (default, score then review), 'score' or 'review'.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AssessmentService;
use Lms\LessonService;

$type = (string) $lesson['lesson_type'];
$mode = $resultMode ?? 'full';

if ($type === 'survey') {
    if ($mode !== 'review') {
        echo '<div class="alert alert-success">Your response has been recorded. Thank you.</div>';
    }
    return;
}

$status = (string) $sub['status'];

// Quizzes and exams show the highest-scoring attempt, unless the latest one
// is still awaiting manual grading.
$bestLabel = false;
if ($status === 'graded' && in_array($type, ['quiz', 'exam'], true)) {
    $best = AssessmentService::bestSubmission((int) $lesson['id'], (int) $sub['user_id']);
    if ($best !== null) {
        $bestLabel = AssessmentService::attemptsUsed((int) $lesson['id'], (int) $sub['user_id']) > 1;
        $sub       = $best;
    }
}

// Score summary
if ($mode !== 'review') {
    if ($status === 'graded') {
        $score = (float) $sub['score'];
        $max   = (float) ($sub['max_score'] ?? 0);
        $pct   = $max > 0 ? round($score / $max * 100) : 0;
        echo '<div class="alert alert-success">' . ($bestLabel ? 'Highest score' : 'Score') . ': <strong>'
           . e((string) $score) . ' / ' . e((string) $max)
           . '</strong> (' . e((string) $pct) . '%)';
        $pass = (int) ($content['pass_score'] ?? 0);
        if ($pass > 0) {
            // Compare the exact percent: the rounded one can cross the pass mark.
            echo ($max > 0 && ($score / $max * 100) >= $pass) ? ' &middot; Passed' : ' &middot; Not passed';
        }
        echo '</div>';
    } else {
        echo '<div class="alert alert-info">Your submission was received and is awaiting grading.</div>';
    }
}

// Answer review, collapsed when the caller sets $reviewCollapsed.
if ($mode !== 'score'
    && $status === 'graded'
    && !empty($content['show_correct'])
    && in_array($type, ['quiz', 'exam'], true)) {
    $collapseReview = !empty($reviewCollapsed);
    if ($collapseReview) {
        echo '<details style="margin-top:12px;"><summary style="cursor:pointer;" class="muted">'
           . 'Review your previous answers</summary>';
    } else {
        echo '<h3>Review</h3>';
    }
    $answers = [];
    foreach (AssessmentService::answers((int) $sub['id']) as $a) {
        $answers[(int) $a['question_id']] = $a;
    }
    // Only questions with an answer row were presented; a question pool draws
    // a subset per attempt.
    $num = 0;
    foreach (AssessmentService::listQuestions((int) $lesson['id']) as $q) {
        if (!isset($answers[(int) $q['id']])) {
            continue;
        }
        $num++;
        $a  = $answers[(int) $q['id']];
        $ok = (int) ($a['is_correct'] ?? 0) === 1;
        $icon = $ok ? 'bi-check-circle-fill' : 'bi-x-circle-fill';
        $col  = $ok ? 'var(--success)' : 'var(--brand)';
        echo '<p><i class="bi ' . e($icon) . '" style="color:' . e($col) . ';"></i> '
           . '<strong>Q' . e((string) $num) . '.</strong> ' . nl2br(e((string) $q['prompt'])) . '</p>';
        if ($q['qtype'] !== 'essay') {
            $correct = array_map(
                static fn ($o) => (string) $o['label'],
                array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1)
            );
            if ($correct !== []) {
                echo '<p class="muted" style="margin-left:24px;">Correct answer: ' . e(implode(', ', $correct)) . '</p>';
            }
        }
        if (trim((string) ($a['feedback'] ?? '')) !== '') {
            echo '<p style="margin-left:24px;"><i class="bi bi-chat-left-text"></i> Instructor feedback: '
               . nl2br(e((string) $a['feedback'])) . '</p>';
        }
        // Missed question: link to its study lesson, if it still exists.
        if (!$ok && !empty($q['remediation_lesson_id'])) {
            $rl = LessonService::getById((int) $q['remediation_lesson_id']);
            if ($rl !== null) {
                $url = '/lessons/view.php?c=' . LessonService::publicId($rl);
                echo '<p style="margin-left:24px;"><i class="bi bi-mortarboard-fill" style="color:var(--brand);"></i> '
                   . 'Study this: <a href="' . e($url) . '">' . e((string) $rl['title']) . '</a></p>';
            }
        }
    }
    if ($collapseReview) {
        echo '</details>';
    }
} elseif ($mode !== 'score' && $status === 'graded' && $type !== 'survey') {
    // No answer review here, so the grader's comments stand alone.
    $num = 0;
    $prompts = [];
    foreach (AssessmentService::listQuestions((int) $lesson['id']) as $q) {
        $prompts[(int) $q['id']] = ++$num;
    }
    foreach (AssessmentService::answers((int) $sub['id']) as $a) {
        if (trim((string) ($a['feedback'] ?? '')) === '') {
            continue;
        }
        $n = $prompts[(int) $a['question_id']] ?? null;
        echo '<p><i class="bi bi-chat-left-text"></i> <strong>Instructor feedback'
           . ($n !== null ? ' (Q' . e((string) $n) . ')' : '') . ':</strong> '
           . nl2br(e((string) $a['feedback'])) . '</p>';
    }
}
