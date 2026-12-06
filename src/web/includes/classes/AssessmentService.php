<?php
/**
 * Assessments: questions, submissions, and grading for the Quiz, Exam, Survey,
 * and Assignment lesson types.
 *
 * Choice and short_text questions are auto-graded (multiple_choice needs the
 * exact correct set); essays are graded by an instructor. Surveys are
 * ungraded and only marked complete.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AssessmentService
{
    public const QTYPES = [
        'single_choice'   => 'Single choice',
        'multiple_choice' => 'Multiple choice',
        'true_false'      => 'True or false',
        'short_text'      => 'Short text',
        'essay'           => 'Essay',
    ];

    public static function isChoice(string $qtype): bool
    {
        return in_array($qtype, ['single_choice', 'multiple_choice', 'true_false'], true);
    }

    public static function autoGradable(string $qtype): bool
    {
        return $qtype !== 'essay';
    }

    /** Whether a lesson type produces a numeric grade (survey does not). */
    public static function isGraded(string $lessonType): bool
    {
        return in_array($lessonType, ['quiz', 'exam', 'assignment'], true);
    }

    /** Whether a score meets the lesson's pass threshold (pass_score 0 always passes). */
    public static function passesThreshold(array $lesson, ?float $score, ?float $max): bool
    {
        $cfg  = LessonService::content($lesson);
        $pass = (int) ($cfg['pass_score'] ?? 0);
        if ($pass <= 0) {
            return true;
        }
        if ($score === null || $max === null || $max <= 0.0) {
            return false;
        }
        return ($score / $max * 100) >= $pass;
    }

    /**
     * Whether a learner has passed every graded assessment (quiz/exam) in a
     * course, judged on the best graded submission. True when there are none.
     */
    public static function courseAssessmentsPassed(int $userId, int $courseId): bool
    {
        $lessons = Database::run(
            "SELECT * FROM lessons
             WHERE course_id = ? AND status = 'published' AND lesson_type IN ('quiz', 'exam')",
            [$courseId]
        )->fetchAll();

        foreach ($lessons as $lesson) {
            $sub = Database::run(
                "SELECT score, max_score FROM assessment_submissions
                 WHERE lesson_id = ? AND user_id = ? AND status = 'graded' AND score IS NOT NULL
                 ORDER BY (score / NULLIF(max_score, 0)) DESC, id DESC
                 LIMIT 1",
                [(int) $lesson['id'], $userId]
            )->fetch();
            if ($sub === false
                || !self::passesThreshold($lesson, (float) $sub['score'], (float) $sub['max_score'])) {
                return false;
            }
        }
        // Hands-on exams need a passing grade too.
        $handsOn = Database::run(
            "SELECT id FROM lessons WHERE course_id = ? AND status = 'published' AND lesson_type = 'rhel_exam'",
            [$courseId]
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($handsOn as $lid) {
            $ok = Database::run(
                "SELECT 1 FROM exam_vm_assignments
                  WHERE user_id = ? AND lesson_id = ? AND mode = 'exam' AND passed = 1 LIMIT 1",
                [$userId, (int) $lid]
            )->fetchColumn();
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /** Mark lesson completion from an outcome, never downgrading an earned one. */
    private static function applyCompletion(int $userId, array $lesson, bool $passed): void
    {
        if ($passed) {
            LessonService::markProgress($userId, $lesson, 'completed');
            return;
        }
        $current = (string) Database::run(
            'SELECT status FROM lesson_progress WHERE user_id = ? AND lesson_id = ?',
            [$userId, (int) $lesson['id']]
        )->fetchColumn();
        if ($current !== 'completed') {
            LessonService::markProgress($userId, $lesson, 'in_progress');
        }
    }

    // ----------------------------------------------------------- authoring
    /**
     * @return array<int, array> questions, each with an 'options' array
     */
    public static function listQuestions(int $lessonId): array
    {
        $questions = Database::run(
            'SELECT * FROM assessment_questions WHERE lesson_id = ? ORDER BY position, id',
            [$lessonId]
        )->fetchAll();
        foreach ($questions as &$q) {
            $q['options'] = Database::run(
                'SELECT * FROM assessment_options WHERE question_id = ? ORDER BY position, id',
                [(int) $q['id']]
            )->fetchAll();
        }
        return $questions;
    }

    public static function getQuestion(int $id): ?array
    {
        $q = Database::run('SELECT * FROM assessment_questions WHERE id = ?', [$id])->fetch();
        return $q ?: null;
    }

    /**
     * The questions a specific attempt presents. With a question bank
     * (questions_to_ask > 0) this is a random subset seeded by (lesson, user,
     * attempt), so the server can reproduce it at grading time.
     *
     * @return array<int, array>
     */
    public static function questionsForAttempt(array $lesson, int $userId, int $attemptNo): array
    {
        $all = self::listQuestions((int) $lesson['id']);
        $n   = (int) (LessonService::content($lesson)['questions_to_ask'] ?? 0);
        if ($n <= 0 || $n >= count($all)) {
            return $all;
        }
        // Seeded Fisher-Yates over the indices.
        $keys = array_keys($all);
        mt_srand((int) crc32((int) $lesson['id'] . ':' . $userId . ':' . $attemptNo));
        for ($i = count($keys) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$keys[$i], $keys[$j]] = [$keys[$j], $keys[$i]];
        }
        mt_srand(); // restore unpredictable randomness for the rest of the request
        $pick = array_slice($keys, 0, $n);
        sort($pick); // present in the lesson's natural order
        return array_map(static fn ($k) => $all[$k], $pick);
    }

    /** TEXT columns hold 65,535 bytes. */
    public const PROMPT_MAX_BYTES = 65535;
    /** points is DECIMAL(6,2). */
    public const POINTS_MAX = 9999.99;
    public const OPTION_LABEL_MAX = 500;

    /** The problem with a question's prompt or points, or null when both are valid. */
    public static function questionError(string $prompt, float $points): ?string
    {
        if (trim($prompt) === '') {
            return 'Enter a prompt for the question.';
        }
        if (strlen($prompt) > self::PROMPT_MAX_BYTES) {
            return 'The prompt is too long (' . number_format(self::PROMPT_MAX_BYTES) . ' bytes at most).';
        }
        if (!is_finite($points) || $points < 0 || $points > self::POINTS_MAX) {
            return 'Points must be a number from 0 to ' . self::POINTS_MAX . '.';
        }
        return null;
    }

    /** The problem with a question's options, or null when they are valid. */
    public static function optionsError(array $options): ?string
    {
        foreach ($options as $opt) {
            $label = $opt['label'] ?? '';
            if (!is_string($label)) {
                return 'Each answer option must be text.';
            }
            if (mb_strlen(trim($label)) > self::OPTION_LABEL_MAX) {
                return 'An answer option is too long (' . self::OPTION_LABEL_MAX . ' characters at most).';
            }
        }
        return null;
    }

    private static function requireValid(?string $problem): void
    {
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
    }

    public static function addQuestion(int $lessonId, string $qtype, string $prompt, float $points, bool $required = true, ?int $remediationLessonId = null): int
    {
        if (!isset(self::QTYPES[$qtype])) {
            throw new \InvalidArgumentException('Unknown question type.');
        }
        self::requireValid(self::questionError($prompt, $points));
        $pos = (int) Database::run(
            'SELECT COALESCE(MAX(position),0)+1 FROM assessment_questions WHERE lesson_id = ?',
            [$lessonId]
        )->fetchColumn();
        Database::run(
            'INSERT INTO assessment_questions (lesson_id, remediation_lesson_id, qtype, prompt, points, position, required) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$lessonId, $remediationLessonId ?: null, $qtype, $prompt, $points, $pos, $required ? 1 : 0]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    public static function updateQuestion(int $id, string $prompt, float $points, bool $required = true, ?int $remediationLessonId = null): void
    {
        self::requireValid(self::questionError($prompt, $points));
        Database::run(
            'UPDATE assessment_questions SET prompt = ?, points = ?, required = ?, remediation_lesson_id = ? WHERE id = ?',
            [$prompt, $points, $required ? 1 : 0, $remediationLessonId ?: null, $id]
        );
    }

    /** Set (or clear, with null) the study lesson a wrong answer should link to. */
    public static function setRemediationLesson(int $questionId, ?int $lessonId): void
    {
        Database::run(
            'UPDATE assessment_questions SET remediation_lesson_id = ? WHERE id = ?',
            [$lessonId ?: null, $questionId]
        );
    }

    public static function deleteQuestion(int $id): void
    {
        Database::run('DELETE FROM assessment_questions WHERE id = ?', [$id]);
    }

    /**
     * Move a question one place up or down, then renumber the lesson's positions.
     *
     * @param string $dir 'up' or 'down'
     */
    public static function moveQuestion(int $lessonId, int $questionId, string $dir): void
    {
        $ids = array_map('intval', Database::run(
            'SELECT id FROM assessment_questions WHERE lesson_id = ? ORDER BY position, id',
            [$lessonId]
        )->fetchAll(\PDO::FETCH_COLUMN));

        $idx = array_search($questionId, $ids, true);
        if ($idx === false) {
            return;
        }
        $swap = $dir === 'up' ? $idx - 1 : $idx + 1;
        if ($swap < 0 || $swap >= count($ids)) {
            return;
        }
        [$ids[$idx], $ids[$swap]] = [$ids[$swap], $ids[$idx]];

        $pos = 0;
        foreach ($ids as $qid) {
            Database::run(
                'UPDATE assessment_questions SET position = ? WHERE id = ? AND lesson_id = ?',
                [$pos++, $qid, $lessonId]
            );
        }
    }

    /**
     * Set a question's options, updating rows in place by position: submitted
     * answers store option ids, so the ids must stay stable.
     *
     * @param array<int, array{label:string, is_correct:bool}> $options
     */
    public static function setOptions(int $questionId, array $options): void
    {
        self::requireValid(self::optionsError($options));
        // Drop blank labels first so positions are contiguous.
        $clean = [];
        foreach ($options as $opt) {
            $label = trim((string) ($opt['label'] ?? ''));
            if ($label !== '') {
                $clean[] = ['label' => $label, 'is_correct' => !empty($opt['is_correct']) ? 1 : 0];
            }
        }

        $existing = array_map('intval', Database::run(
            'SELECT id FROM assessment_options WHERE question_id = ? ORDER BY position, id',
            [$questionId]
        )->fetchAll(\PDO::FETCH_COLUMN));

        foreach ($clean as $pos => $opt) {
            if (isset($existing[$pos])) {
                Database::run(
                    'UPDATE assessment_options SET label = ?, is_correct = ?, position = ? WHERE id = ?',
                    [$opt['label'], $opt['is_correct'], $pos, $existing[$pos]]
                );
            } else {
                Database::run(
                    'INSERT INTO assessment_options (question_id, label, is_correct, position) VALUES (?, ?, ?, ?)',
                    [$questionId, $opt['label'], $opt['is_correct'], $pos]
                );
            }
        }
        for ($i = count($clean); $i < count($existing); $i++) {
            Database::run('DELETE FROM assessment_options WHERE id = ?', [$existing[$i]]);
        }
    }

    /**
     * Copy a lesson's questions and options onto another lesson. Study links
     * still name the source lessons; remapStudyLinks() settles them.
     */
    public static function copyQuestions(int $fromLessonId, int $toLessonId): int
    {
        $copied = 0;
        foreach (self::listQuestions($fromLessonId) as $q) {
            Database::run(
                'INSERT INTO assessment_questions (lesson_id, remediation_lesson_id, qtype, prompt, points, position, required)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $toLessonId,
                    $q['remediation_lesson_id'] !== null ? (int) $q['remediation_lesson_id'] : null,
                    (string) $q['qtype'],
                    (string) $q['prompt'],
                    $q['points'],
                    (int) $q['position'],
                    (int) ($q['required'] ?? 1),
                ]
            );
            $newQuestionId = (int) Database::pdo()->lastInsertId();
            foreach ($q['options'] as $o) {
                Database::run(
                    'INSERT INTO assessment_options (question_id, label, is_correct, position) VALUES (?, ?, ?, ?)',
                    [$newQuestionId, (string) $o['label'], (int) $o['is_correct'], (int) $o['position']]
                );
            }
            $copied++;
        }
        return $copied;
    }

    /**
     * Settle the study links of copied questions: a link to a lesson that was
     * copied too follows the copy, a link to another lesson of the same course
     * is kept, and anything else is cleared.
     *
     * @param array<int, int> $lessonMap source lesson id => its copy
     */
    public static function remapStudyLinks(array $lessonMap): void
    {
        foreach ($lessonMap as $newLessonId) {
            $rows = Database::run(
                'SELECT q.id, q.remediation_lesson_id, l.course_id,
                        (SELECT t.course_id FROM lessons t WHERE t.id = q.remediation_lesson_id) AS target_course
                   FROM assessment_questions q
                   JOIN lessons l ON l.id = q.lesson_id
                  WHERE q.lesson_id = ? AND q.remediation_lesson_id IS NOT NULL',
                [(int) $newLessonId]
            )->fetchAll();
            foreach ($rows as $row) {
                $old = (int) $row['remediation_lesson_id'];
                if (isset($lessonMap[$old])) {
                    $target = (int) $lessonMap[$old];
                } elseif ($row['target_course'] !== null && (int) $row['target_course'] === (int) $row['course_id']) {
                    continue;
                } else {
                    $target = null;
                }
                Database::run(
                    'UPDATE assessment_questions SET remediation_lesson_id = ? WHERE id = ?',
                    [$target, (int) $row['id']]
                );
            }
        }
    }

    // ----------------------------------------------------------- attempts
    public static function attemptsUsed(int $lessonId, int $userId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM assessment_submissions WHERE lesson_id = ? AND user_id = ?',
            [$lessonId, $userId]
        )->fetchColumn();
    }

    public static function latestSubmission(int $lessonId, int $userId): ?array
    {
        $s = Database::run(
            'SELECT * FROM assessment_submissions WHERE lesson_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1',
            [$lessonId, $userId]
        )->fetch();
        return $s ?: null;
    }

    /**
     * The learner's highest-scoring graded submission for a lesson (ties go to
     * the most recent), or null. This is the attempt that counts.
     */
    public static function bestSubmission(int $lessonId, int $userId): ?array
    {
        $s = Database::run(
            "SELECT * FROM assessment_submissions
             WHERE lesson_id = ? AND user_id = ? AND status = 'graded' AND score IS NOT NULL
             ORDER BY (score / NULLIF(max_score, 0)) DESC, id DESC
             LIMIT 1",
            [$lessonId, $userId]
        )->fetch();
        return $s ?: null;
    }

    /**
     * Delete every learner's submissions and progress for one assessment
     * lesson. The caller re-evaluates certificates for the affected users.
     *
     * @return array{submissions:int, user_ids:array<int,int>}
     */
    public static function resetForLesson(int $lessonId): array
    {
        $userIds = array_map('intval', Database::run(
            'SELECT user_id FROM assessment_submissions WHERE lesson_id = ?
             UNION
             SELECT user_id FROM lesson_progress WHERE lesson_id = ?',
            [$lessonId, $lessonId]
        )->fetchAll(\PDO::FETCH_COLUMN));

        $count = (int) Database::run(
            'SELECT COUNT(*) FROM assessment_submissions WHERE lesson_id = ?',
            [$lessonId]
        )->fetchColumn();

        Database::run('DELETE FROM assessment_submissions WHERE lesson_id = ?', [$lessonId]);
        Database::run('DELETE FROM lesson_progress WHERE lesson_id = ?', [$lessonId]);

        return ['submissions' => $count, 'user_ids' => $userIds];
    }

    /**
     * Delete one learner's submissions and progress for an assessment lesson.
     * The caller re-evaluates the certificate. Returns the count removed.
     */
    public static function resetForUser(int $lessonId, int $userId): int
    {
        $count = (int) Database::run(
            'SELECT COUNT(*) FROM assessment_submissions WHERE lesson_id = ? AND user_id = ?',
            [$lessonId, $userId]
        )->fetchColumn();

        Database::run('DELETE FROM assessment_submissions WHERE lesson_id = ? AND user_id = ?', [$lessonId, $userId]);
        Database::run('DELETE FROM lesson_progress WHERE lesson_id = ? AND user_id = ?', [$lessonId, $userId]);

        return $count;
    }

    /** Attempts allowed from lesson config (0 = unlimited). */
    public static function attemptsAllowed(array $lesson): int
    {
        $cfg = LessonService::content($lesson);
        return (int) ($cfg['attempts_allowed'] ?? 0);
    }

    public static function canAttempt(array $lesson, int $userId): bool
    {
        $allowed = self::attemptsAllowed($lesson);
        if ($allowed <= 0) {
            return true;
        }
        return self::attemptsUsed((int) $lesson['id'], $userId) < $allowed;
    }

    /** Whether the learner already has a graded submission that passes this lesson. */
    public static function hasPassed(array $lesson, int $userId): bool
    {
        $sub = Database::run(
            "SELECT score, max_score FROM assessment_submissions
             WHERE lesson_id = ? AND user_id = ? AND status = 'graded' AND score IS NOT NULL
             ORDER BY (score / NULLIF(max_score, 0)) DESC, id DESC
             LIMIT 1",
            [(int) $lesson['id'], $userId]
        )->fetch();
        if ($sub === false) {
            return false;
        }
        return self::passesThreshold($lesson, (float) $sub['score'], (float) $sub['max_score']);
    }

    /** Minutes allowed for a timed exam (0 = untimed). Only an Exam lesson is ever timed. */
    public static function timeLimitMinutes(array $lesson): int
    {
        if ((string) ($lesson['lesson_type'] ?? '') !== 'exam') {
            return 0;
        }
        return max(0, (int) (LessonService::content($lesson)['time_limit_minutes'] ?? 0));
    }

    /** The learner's open (in-progress) attempt for a lesson, if any. */
    public static function currentInProgress(int $lessonId, int $userId): ?array
    {
        $r = Database::run(
            "SELECT * FROM assessment_submissions
             WHERE lesson_id = ? AND user_id = ? AND status = 'in_progress'
             ORDER BY id DESC LIMIT 1",
            [$lessonId, $userId]
        )->fetch();
        return $r ?: null;
    }

    /**
     * Return the learner's open attempt, starting one if none exists and
     * attempts remain (this anchors a timed exam's clock). Null when no
     * further attempt is allowed.
     *
     * @return array<string,mixed>|null
     */
    public static function ensureAttempt(array $lesson, int $userId): ?array
    {
        $lessonId = (int) $lesson['id'];
        self::lockAttempts($lessonId, $userId);
        $existing = self::currentInProgress($lessonId, $userId);
        if ($existing !== null) {
            return $existing;
        }
        if (!self::canAttempt($lesson, $userId)) {
            return null;
        }
        $attempt = self::attemptsUsed($lessonId, $userId) + 1;
        Database::run(
            "INSERT INTO assessment_submissions (lesson_id, course_id, user_id, attempt_no, status)
             VALUES (?, ?, ?, ?, 'in_progress')",
            [$lessonId, (int) $lesson['course_id'], $userId, $attempt]
        );
        return self::getSubmission((int) Database::pdo()->lastInsertId());
    }

    /**
     * Per-learner, per-lesson database lock so concurrent submissions cannot
     * each claim the last attempt. Released when the connection closes.
     */
    public static function lockAttempts(int $lessonId, int $userId): void
    {
        Database::run('SELECT GET_LOCK(?, 15)', [self::attemptLockName($lessonId, $userId)])->fetchColumn();
    }

    private static function attemptLockName(int $lessonId, int $userId): string
    {
        return 'lms_attempt_' . $lessonId . '_' . $userId;
    }

    /** Epoch deadline for a started attempt, or null when the lesson is untimed. */
    public static function attemptDeadline(array $lesson, array $submission): ?int
    {
        $minutes = self::timeLimitMinutes($lesson);
        if ($minutes <= 0) {
            return null;
        }
        $start = Database::epoch((string) $submission['created_at']);
        return $start !== null ? $start + $minutes * 60 : null;
    }

    // --------------------------------------------------------- submission
    /** Cut text to what a TEXT column holds, on a character boundary. */
    private static function fitText(string $text): string
    {
        return mb_strcut($text, 0, 65535, 'UTF-8');
    }

    /**
     * Record a submission and auto-grade what can be graded.
     *
     * @param array<int, mixed> $answers   question id => selected option id(s) or text
     * @param array<int, int>   $fileMedia question id => uploaded media asset id
     * @return int submission id
     */
    public static function submit(array $lesson, int $userId, int $courseId, array $answers, array $fileMedia = [], ?int $submissionId = null): int
    {
        $lessonId  = (int) $lesson['id'];
        $ungraded  = ($lesson['lesson_type'] === 'survey');

        // Reuse a valid started attempt (timed exams), otherwise open a new one.
        $reuse = false;
        $attemptNo = 0;
        if ($submissionId !== null) {
            $started = self::getSubmission($submissionId);
            if ($started !== null
                && (int) $started['lesson_id'] === $lessonId
                && (int) $started['user_id'] === $userId
                && (string) $started['status'] === 'in_progress') {
                $reuse = true;
                $attemptNo = (int) $started['attempt_no'];
                Database::run('DELETE FROM assessment_answers WHERE submission_id = ?', [$submissionId]);
            } else {
                $submissionId = null;
            }
        }
        if (!$reuse) {
            $attemptNo = self::attemptsUsed($lessonId, $userId) + 1;
            Database::run(
                'INSERT INTO assessment_submissions (lesson_id, course_id, user_id, attempt_no, status)
                 VALUES (?, ?, ?, ?, ?)',
                [$lessonId, $courseId, $userId, $attemptNo, 'in_progress']
            );
            $submissionId = (int) Database::pdo()->lastInsertId();
        }

        // Grade exactly the questions this attempt was presented, reproduced
        // server-side; the client has no say in which ones count.
        $questions = self::questionsForAttempt($lesson, $userId, $attemptNo);

        $maxScore = 0.0;
        $autoScore = 0.0;
        $needsManual = false;
        $missingRequired = false;   // a required question left blank (surveys only)

        foreach ($questions as $q) {
            $qid    = (int) $q['id'];
            $qtype  = (string) $q['qtype'];
            $points = (float) $q['points'];
            $maxScore += $points;

            $selectedIds = null;
            $answerText  = null;
            $mediaId     = $fileMedia[$qid] ?? null;
            $awarded     = null;
            $isCorrect   = null;
            $answered    = false;

            if (self::isChoice($qtype)) {
                $raw = $answers[$qid] ?? [];
                $chosen = array_map('intval', is_array($raw) ? $raw : [$raw]);
                $chosen = array_values(array_filter($chosen, static fn ($v) => $v > 0));
                $selectedIds = implode(',', $chosen);
                $answered    = $chosen !== [];

                if (!$ungraded) {
                    $correct = array_map(
                        'intval',
                        array_column(array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1), 'id')
                    );
                    sort($chosen);
                    sort($correct);
                    $isCorrect = ($chosen === $correct && $correct !== []) ? 1 : 0;
                    $awarded   = $isCorrect ? $points : 0.0;
                    $autoScore += (float) $awarded;
                }
            } elseif ($qtype === 'short_text') {
                $answerText = self::fitText(trim((string) ($answers[$qid] ?? '')));
                $answered   = $answerText !== '';
                if (!$ungraded) {
                    $norm = strtolower($answerText);
                    $correctLabels = array_map(
                        static fn ($o) => strtolower(trim((string) $o['label'])),
                        array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1)
                    );
                    $isCorrect = ($norm !== '' && in_array($norm, $correctLabels, true)) ? 1 : 0;
                    $awarded   = $isCorrect ? $points : 0.0;
                    $autoScore += (float) $awarded;
                }
            } else { // essay
                $answerText = self::fitText(trim((string) ($answers[$qid] ?? '')));
                $answered   = $answerText !== '' || $mediaId !== null;
                if (!$ungraded) {
                    $needsManual = true; // awaits manual grading
                }
            }

            if ($ungraded && (int) ($q['required'] ?? 1) === 1 && !$answered) {
                $missingRequired = true;
            }

            Database::run(
                'INSERT INTO assessment_answers
                    (submission_id, question_id, selected_option_ids, answer_text, answer_media_id, points_awarded, is_correct)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$submissionId, $qid, $selectedIds, $answerText, $mediaId, $awarded, $isCorrect]
            );
        }

        if ($ungraded) {
            $status = 'submitted';
            $score  = null;
            $max    = null;
        } elseif ($needsManual) {
            $status = 'submitted';       // partial auto-grade; instructor finishes
            $score  = $autoScore;
            $max    = $maxScore;
        } else {
            $status = 'graded';
            $score  = $autoScore;
            $max    = $maxScore;
        }

        Database::run(
            'UPDATE assessment_submissions SET status = ?, score = ?, max_score = ?, submitted_at = NOW(),
                    graded_at = IF(? = "graded", NOW(), NULL) WHERE id = ?',
            [$status, $score, $max, $status, $submissionId]
        );

        // A survey completes once every required question is answered; a
        // graded lesson only when its score meets the pass threshold.
        $passed = $ungraded
            ? !$missingRequired
            : ($status === 'graded' && self::passesThreshold($lesson, $score, $max));
        self::applyCompletion($userId, $lesson, $passed);

        AuditLog::record('assessment_submit', $userId, 'lesson', $lessonId, 'submission=' . $submissionId);

        // 'submitted' awaits manual grading: alert the instructors. 'graded'
        // emails the learner the result and tells the instructors. Surveys
        // never notify.
        if (!$ungraded && in_array($status, ['submitted', 'graded'], true)) {
            $courseRow = CourseService::getById($courseId);
            $student   = UserService::getById($userId);
            if ($courseRow !== null && $student !== null) {
                if ($status === 'submitted') {
                    NotificationService::assessmentAwaitingGrading($submissionId, $lesson, $courseRow, $student);
                } else {
                    $graded = self::getSubmission($submissionId) ?? [];
                    NotificationService::assessmentGraded($submissionId, $userId, $lesson, $courseRow, $graded);
                    NotificationService::assessmentCompleted($submissionId, $lesson, $courseRow, $student, $graded);
                }
            }
        }
        return $submissionId;
    }

    /**
     * Save draft answers onto an open attempt without grading it, so a timed
     * exam can be resumed. Replaces the previous draft.
     */
    public static function saveDraft(array $lesson, int $submissionId, array $answers): void
    {
        $questions = [];
        foreach (self::listQuestions((int) $lesson['id']) as $q) {
            $questions[(int) $q['id']] = $q;
        }

        Database::run('DELETE FROM assessment_answers WHERE submission_id = ?', [$submissionId]);
        foreach ($questions as $qid => $q) {
            $qtype = (string) $q['qtype'];
            if (self::isChoice($qtype)) {
                $raw = $answers[$qid] ?? [];
                $chosen = array_values(array_filter(
                    array_map('intval', is_array($raw) ? $raw : [$raw]),
                    static fn ($v) => $v > 0
                ));
                if ($chosen === []) {
                    continue;
                }
                Database::run(
                    'INSERT INTO assessment_answers (submission_id, question_id, selected_option_ids) VALUES (?, ?, ?)',
                    [$submissionId, $qid, implode(',', $chosen)]
                );
            } else {
                $text = self::fitText(trim((string) ($answers[$qid] ?? '')));
                if ($text === '') {
                    continue;
                }
                Database::run(
                    'INSERT INTO assessment_answers (submission_id, question_id, answer_text) VALUES (?, ?, ?)',
                    [$submissionId, $qid, $text]
                );
            }
        }
    }

    /**
     * Finalize an open attempt by grading its saved draft (timed exam expiry).
     * Safe to call from several places at once: one conditional UPDATE claims
     * the attempt, and a caller that loses the claim changes nothing.
     */
    public static function finalizeFromDraft(array $lesson, int $userId, int $courseId, int $submissionId, int $lockWait = 15): int
    {
        $lessonId = (int) $lesson['id'];
        $lock     = self::attemptLockName($lessonId, $userId);
        if (!Database::lock($lock, $lockWait)) {
            return $submissionId;
        }
        $pdo   = Database::pdo();
        $owned = !$pdo->inTransaction();
        try {
            if ($owned) {
                $pdo->beginTransaction();
            }
            $claimed = Database::run(
                "UPDATE assessment_submissions SET submitted_at = UTC_TIMESTAMP()
                  WHERE id = ? AND lesson_id = ? AND user_id = ? AND status = 'in_progress'",
                [$submissionId, $lessonId, $userId]
            )->rowCount();
            if ($claimed === 1) {
                $answers   = [];
                $fileMedia = [];
                foreach (self::answers($submissionId) as $a) {
                    $qid = (int) $a['question_id'];
                    if (($a['selected_option_ids'] ?? '') !== '') {
                        $answers[$qid] = array_values(array_filter(array_map('intval', explode(',', (string) $a['selected_option_ids']))));
                    } elseif (($a['answer_text'] ?? null) !== null && $a['answer_text'] !== '') {
                        $answers[$qid] = (string) $a['answer_text'];
                    }
                    if (!empty($a['answer_media_id'])) {
                        $fileMedia[$qid] = (int) $a['answer_media_id'];
                    }
                }
                self::submit($lesson, $userId, $courseId, $answers, $fileMedia, $submissionId);
            }
            if ($owned) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($owned && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            Database::unlock($lock);
        }
        return $submissionId;
    }

    /** Seconds after the deadline before the worker closes an attempt; longer than the page's own grace. */
    public const EXPIRY_SWEEP_GRACE = 120;

    /**
     * Finalize timed exam attempts whose deadline has passed and whose learner
     * never came back, grading what was autosaved. An open attempt on a lesson
     * that is no longer timed has no clock to wait for and is closed too.
     * Returns the number closed.
     */
    public static function finalizeExpired(int $limit = 100): int
    {
        $rows = Database::run(
            "SELECT s.id, s.lesson_id, s.user_id, s.course_id, s.created_at
               FROM assessment_submissions s
              WHERE s.status = 'in_progress'
                AND s.created_at < (UTC_TIMESTAMP() - INTERVAL ? SECOND)
              ORDER BY s.id
              LIMIT " . max(1, min(500, $limit)),
            [self::EXPIRY_SWEEP_GRACE]
        )->fetchAll();

        $closed  = 0;
        $lessons = [];
        foreach ($rows as $row) {
            $lessonId = (int) $row['lesson_id'];
            $lessons[$lessonId] ??= LessonService::getById($lessonId);
            $lesson = $lessons[$lessonId];
            if ($lesson === null) {
                continue;
            }
            $deadline = self::attemptDeadline($lesson, $row);
            if ($deadline !== null && time() <= $deadline + self::EXPIRY_SWEEP_GRACE) {
                continue;
            }
            $subId  = (int) $row['id'];
            $userId = (int) $row['user_id'];
            try {
                // No wait on the lock: a learner mid-submit keeps the attempt.
                self::finalizeFromDraft($lesson, $userId, (int) $row['course_id'], $subId, 0);
                $after = self::getSubmission($subId);
                if ($after === null || (string) $after['status'] === 'in_progress') {
                    continue;
                }
                $closed++;
                $course = CourseService::getById((int) $row['course_id']);
                if ($course !== null) {
                    CertificateService::recordIfComplete($userId, $course);
                }
            } catch (\Throwable $e) {
                error_log('finalizeExpired: submission ' . $subId . ': ' . get_class($e));
            }
        }
        return $closed;
    }

    // ------------------------------------------------------------ results
    public static function getSubmission(int $id): ?array
    {
        $s = Database::run('SELECT * FROM assessment_submissions WHERE id = ?', [$id])->fetch();
        return $s ?: null;
    }

    /**
     * @return array<int, array>
     */
    public static function answers(int $submissionId): array
    {
        return Database::run(
            'SELECT * FROM assessment_answers WHERE submission_id = ? ORDER BY id',
            [$submissionId]
        )->fetchAll();
    }

    /**
     * @return array<int, array>
     */
    public static function listSubmissions(int $lessonId): array
    {
        return Database::run(
            'SELECT s.*, u.username, u.full_name FROM assessment_submissions s
             JOIN users u ON u.id = s.user_id
             WHERE s.lesson_id = ? ORDER BY s.submitted_at DESC, s.id DESC',
            [$lessonId]
        )->fetchAll();
    }

    /**
     * Aggregate survey responses: option tallies for choice questions and the
     * collected text for text questions.
     *
     * @return array{respondents:int, questions:array<int,array>}
     */
    public static function aggregateResponses(int $lessonId): array
    {
        $respondents = (int) Database::run(
            "SELECT COUNT(DISTINCT user_id) FROM assessment_submissions
             WHERE lesson_id = ? AND status IN ('submitted','graded')",
            [$lessonId]
        )->fetchColumn();

        $out = ['respondents' => $respondents, 'questions' => []];
        foreach (self::listQuestions($lessonId) as $q) {
            $qid   = (int) $q['id'];
            $entry = ['prompt' => (string) $q['prompt'], 'qtype' => (string) $q['qtype']];

            if (self::isChoice((string) $q['qtype'])) {
                $counts = [];
                foreach ($q['options'] as $o) {
                    $counts[(int) $o['id']] = ['label' => (string) $o['label'], 'count' => 0];
                }
                $rows = Database::run(
                    "SELECT aa.selected_option_ids FROM assessment_answers aa
                     JOIN assessment_submissions s ON s.id = aa.submission_id
                     WHERE aa.question_id = ? AND s.lesson_id = ? AND s.status IN ('submitted','graded')",
                    [$qid, $lessonId]
                )->fetchAll(\PDO::FETCH_COLUMN);
                foreach ($rows as $sel) {
                    foreach (array_filter(array_map('intval', explode(',', (string) $sel))) as $oid) {
                        if (isset($counts[$oid])) {
                            $counts[$oid]['count']++;
                        }
                    }
                }
                $entry['options'] = array_values($counts);
            } else {
                $entry['texts'] = Database::run(
                    "SELECT aa.answer_text FROM assessment_answers aa
                     JOIN assessment_submissions s ON s.id = aa.submission_id
                     WHERE aa.question_id = ? AND s.lesson_id = ? AND s.status IN ('submitted','graded')
                       AND aa.answer_text IS NOT NULL AND aa.answer_text <> ''",
                    [$qid, $lessonId]
                )->fetchAll(\PDO::FETCH_COLUMN);
            }
            $out['questions'][] = $entry;
        }
        return $out;
    }

    /**
     * Regrade every submission of a lesson after a question's answer or points
     * change. Essay points are kept. Returns the number of submissions touched.
     */
    public static function regradeLesson(int $lessonId): int
    {
        $questions = [];
        foreach (self::listQuestions($lessonId) as $q) {
            $questions[(int) $q['id']] = $q;
        }

        $lesson = LessonService::getById($lessonId);
        $subs = Database::run(
            "SELECT * FROM assessment_submissions WHERE lesson_id = ? AND status IN ('submitted','graded')",
            [$lessonId]
        )->fetchAll();

        $count = 0;
        foreach ($subs as $sub) {
            $submissionId = (int) $sub['id'];
            // Max score covers only the questions this submission was asked.
            $maxScore = 0.0;
            foreach (self::answers($submissionId) as $a) {
                $q = $questions[(int) $a['question_id']] ?? null;
                if ($q === null) {
                    continue;
                }
                $maxScore += (float) $q['points'];
                if ((string) $q['qtype'] === 'essay') {
                    continue; // essays are graded by hand; leave them alone
                }
                $qtype  = (string) $q['qtype'];
                $points = (float) $q['points'];
                $isCorrect = 0;

                if (self::isChoice($qtype)) {
                    $chosen = array_values(array_filter(array_map('intval', explode(',', (string) $a['selected_option_ids']))));
                    $correct = array_map(
                        'intval',
                        array_column(array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1), 'id')
                    );
                    sort($chosen);
                    sort($correct);
                    $isCorrect = ($chosen === $correct && $correct !== []) ? 1 : 0;
                } elseif ($qtype === 'short_text') {
                    $norm = strtolower(trim((string) $a['answer_text']));
                    $correctLabels = array_map(
                        static fn ($o) => strtolower(trim((string) $o['label'])),
                        array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1)
                    );
                    $isCorrect = ($norm !== '' && in_array($norm, $correctLabels, true)) ? 1 : 0;
                }
                $awarded = $isCorrect ? $points : 0.0;
                Database::run(
                    'UPDATE assessment_answers SET points_awarded = ?, is_correct = ? WHERE id = ?',
                    [$awarded, $isCorrect, (int) $a['id']]
                );
            }

            $score = (float) Database::run(
                'SELECT COALESCE(SUM(points_awarded),0) FROM assessment_answers WHERE submission_id = ?',
                [$submissionId]
            )->fetchColumn();
            Database::run(
                'UPDATE assessment_submissions SET score = ?, max_score = ? WHERE id = ?',
                [$score, $maxScore, $submissionId]
            );

            // Only fully graded submissions get completion re-evaluated.
            if ($lesson !== null && (string) $sub['status'] === 'graded') {
                self::applyCompletion((int) $sub['user_id'], $lesson, self::passesThreshold($lesson, $score, $maxScore));
            }
            $count++;
        }
        return $count;
    }

    // ------------------------------------------------------ manual grading
    /** An attempt the learner is still working on; it cannot be graded yet. */
    public static function isOpen(array $submission): bool
    {
        return (string) ($submission['status'] ?? '') === 'in_progress';
    }

    public static function gradeAnswer(int $submissionId, int $answerId, float $points, string $feedback): void
    {
        if (!is_finite($points)) {
            $points = 0.0;
        }
        // Scoped to the submission the grader was authorized for, and clamped
        // to what the question is worth.
        Database::run(
            'UPDATE assessment_answers a
               JOIN assessment_questions q ON q.id = a.question_id
                SET a.points_awarded = LEAST(GREATEST(?, 0), q.points), a.feedback = ?
              WHERE a.id = ? AND a.submission_id = ?
                AND EXISTS (SELECT 1 FROM assessment_submissions s
                             WHERE s.id = a.submission_id AND s.status <> "in_progress")',
            [$points, self::fitText($feedback), $answerId, $submissionId]
        );
    }

    /** Recompute the total from the per-answer awards and mark the submission graded. */
    public static function finalizeGrade(int $submissionId, int $graderId): void
    {
        $sub = self::getSubmission($submissionId);
        if ($sub === null || self::isOpen($sub)) {
            return;
        }
        $total = (float) Database::run(
            'SELECT COALESCE(SUM(points_awarded),0) FROM assessment_answers WHERE submission_id = ?',
            [$submissionId]
        )->fetchColumn();

        Database::run(
            'UPDATE assessment_submissions SET score = ?, status = "graded", graded_at = NOW(), graded_by = ?
              WHERE id = ? AND status <> "in_progress"',
            [$total, $graderId, $submissionId]
        );

        $lesson = LessonService::getById((int) $sub['lesson_id']);
        if ($lesson !== null) {
            $max    = isset($sub['max_score']) ? (float) $sub['max_score'] : null;
            $passed = self::passesThreshold($lesson, $total, $max);
            self::applyCompletion((int) $sub['user_id'], $lesson, $passed);

            $courseRow = CourseService::getById((int) $sub['course_id']);
            if ($courseRow !== null) {
                NotificationService::assessmentGraded(
                    $submissionId,
                    (int) $sub['user_id'],
                    $lesson,
                    $courseRow,
                    self::getSubmission($submissionId) ?? $sub
                );
            }
        }
        AuditLog::record('assessment_grade', $graderId, 'lesson', (int) $sub['lesson_id'], 'submission=' . $submissionId);
    }

    /**
     * Override a submission's overall score from the gradebook (clamped to the
     * attempt's max), then re-derive completion from the best graded attempt.
     * The caller re-checks the certificate. Returns the score set.
     */
    public static function setScore(int $submissionId, float $score, int $graderId): float
    {
        $sub = self::getSubmission($submissionId);
        if ($sub === null || self::isOpen($sub)) {
            return 0.0;
        }
        $max = ($sub['max_score'] ?? null) !== null ? (float) $sub['max_score'] : null;
        // score is DECIMAL(7,2).
        $score = is_finite($score) ? min($score, 99999.99) : 0.0;
        $score = max(0.0, $max !== null && $max > 0 ? min($score, $max) : $score);

        Database::run(
            'UPDATE assessment_submissions SET score = ?, status = "graded", graded_at = NOW(), graded_by = ?
              WHERE id = ? AND status <> "in_progress"',
            [$score, $graderId, $submissionId]
        );

        $lesson = LessonService::getById((int) $sub['lesson_id']);
        if ($lesson !== null) {
            $userId = (int) $sub['user_id'];
            // Completion follows the best graded attempt.
            LessonService::markProgress($userId, $lesson, self::hasPassed($lesson, $userId) ? 'completed' : 'in_progress');

            $courseRow = CourseService::getById((int) $sub['course_id']);
            if ($courseRow !== null) {
                NotificationService::assessmentGraded(
                    $submissionId,
                    $userId,
                    $lesson,
                    $courseRow,
                    self::getSubmission($submissionId) ?? $sub
                );
            }
        }
        AuditLog::record('assessment_grade_manual', $graderId, 'lesson', (int) $sub['lesson_id'], 'submission=' . $submissionId . ';score=' . $score);
        return $score;
    }
}
