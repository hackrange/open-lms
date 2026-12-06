<?php
/**
 * Access requests for invitation-only courses: the survey a learner fills
 * in, the review record it creates, and the alert it emails.
 *
 * The form, stored answers, review screen and email are all generated from
 * questions(), and every posted answer is validated against it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AccessRequestService
{
    /** How long a learner has to wait before re-applying after a decline. */
    private const REAPPLY_DAYS = 30;

    /** Self-rating scale of the earlier form, kept so stored ratings still read. */
    private const SCALE_MIN = 0;
    private const SCALE_MAX = 10;

    /** @var array<string, string> familiarity levels for the background questions */
    private const FAMILIARITY = [
        'none'         => 'No experience',
        'basic'        => 'Basic: I can find my way around',
        'intermediate' => 'Intermediate: comfortable day to day',
        'advanced'     => 'Advanced: I support and troubleshoot for others',
        'expert'       => 'Expert: I design, automate, and lead the work',
    ];

    /** @var array<string, string> */
    private const YES_NO = ['yes' => 'Yes', 'no' => 'No'];

    /** @var array<string, string> section headings, in display order */
    public const SECTIONS = [
        'goals'      => 'Why this course',
        'background' => 'Your background',
        'domains'    => 'Self-ratings',
        'commitment' => 'Time commitment',
        'other'      => 'Anything else',
    ];

    /**
     * The survey definition. Each entry: key, section, type (textarea, choice,
     * scale, yesno), label, optional help text, and whether it is required.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function questions(): array
    {
        return [
            [
                'key'      => 'reason',
                'section'  => 'goals',
                'type'     => 'textarea',
                'label'    => 'Why do you want to enroll in this course?',
                'help'     => 'What brought you here, and why now?',
                'required' => true,
                'max'      => 2000,
            ],
            [
                'key'      => 'accomplish',
                'section'  => 'goals',
                'type'     => 'textarea',
                'label'    => 'What do you want to accomplish?',
                'help'     => 'The role, skills, or certification you are working toward.',
                'required' => true,
                'max'      => 2000,
            ],
            [
                'key'      => 'experience',
                'section'  => 'background',
                'type'     => 'textarea',
                'label'    => 'What experience do you already have with this subject?',
                'help'     => 'Related work, study, or self-teaching. "None yet" is a fine answer.',
                'required' => true,
                'max'      => 2000,
            ],
            [
                'key'      => 'commit_hours',
                'section'  => 'commitment',
                'type'     => 'yesno',
                'label'    => 'Can you commit the time this course needs every week?',
                'options'  => self::YES_NO,
                'required' => true,
            ],
            [
                'key'      => 'notes',
                'section'  => 'other',
                'type'     => 'textarea',
                'label'    => 'Anything else we should know?',
                'help'     => 'Optional.',
                'required' => false,
                'max'      => 2000,
            ],
        ];
    }

    /**
     * Questions the form no longer asks. Never offered or validated; they only
     * label answers stored by the earlier form.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function retiredQuestions(): array
    {
        $scale = static fn (string $key, string $label): array => [
            'key' => $key, 'section' => 'domains', 'type' => 'scale', 'label' => $label, 'required' => false,
        ];

        return [
            [
                'key' => 'windows_admin', 'section' => 'background', 'type' => 'choice',
                'label' => 'Familiarity with Microsoft Windows administration',
                'options' => self::FAMILIARITY, 'required' => false,
            ],
            [
                'key' => 'linux_cli', 'section' => 'background', 'type' => 'choice',
                'label' => 'Familiarity with the Linux command line',
                'options' => self::FAMILIARITY, 'required' => false,
            ],
            $scale('domain_red_team', 'Red Team'),
            $scale('domain_offensive', 'Offensive Security'),
            $scale('domain_grc', 'Governance, Risk, and Compliance (GRC)'),
            $scale('domain_cloud', 'Cloud Security'),
            $scale('domain_ai_governance', 'AI Governance'),
            [
                'key' => 'commit_meetings', 'section' => 'commitment', 'type' => 'yesno',
                'label' => 'Will attend the required instructor-led meetings',
                'options' => self::YES_NO, 'required' => false,
            ],
        ];
    }

    /**
     * The questions to show for one stored application: the current form plus
     * any retired question it answered, grouped in section order.
     *
     * @param array<string, mixed> $answers
     * @return array<int, array<string, mixed>>
     */
    public static function questionsFor(array $answers): array
    {
        $all = self::questions();
        foreach (self::retiredQuestions() as $q) {
            if (trim((string) ($answers[(string) $q['key']] ?? '')) !== '') {
                $all[] = $q;
            }
        }
        $out = [];
        foreach (array_keys(self::SECTIONS) as $section) {
            foreach ($all as $q) {
                if ((string) $q['section'] === $section) {
                    $out[] = $q;
                }
            }
        }
        return $out;
    }

    /** The 0 to 10 self-rating choices, labelled at the ends. */
    public static function scaleOptions(): array
    {
        $out = [];
        for ($i = self::SCALE_MIN; $i <= self::SCALE_MAX; $i++) {
            $label = (string) $i;
            if ($i === self::SCALE_MIN) {
                $label .= ' - no exposure';
            } elseif ($i === self::SCALE_MAX) {
                $label .= ' - expert';
            }
            $out[(string) $i] = $label;
        }
        return $out;
    }

    /** The selectable values for a question, or an empty array for free text. */
    public static function optionsFor(array $question): array
    {
        if (($question['type'] ?? '') === 'scale') {
            return self::scaleOptions();
        }
        return (array) ($question['options'] ?? []);
    }

    /** Whether a course accepts access requests right now. */
    public static function openFor(array $course): bool
    {
        return (int) ($course['allow_access_request'] ?? 0) === 1
            && ($course['status'] ?? '') === 'published'
            && (int) ($course['allow_self_enroll'] ?? 0) !== 1
            // A shut enrollment window closes applications too.
            && CourseService::enrollmentOpen($course);
    }

    // ------------------------------------------------------------- validation

    /**
     * Validate a posted survey against the definition.
     *
     * @param array<string, mixed> $input raw $_POST
     * @return array{answers: array<string, string>, errors: array<string, string>}
     */
    public static function validate(array $input): array
    {
        $answers = [];
        $errors  = [];

        foreach (self::questions() as $q) {
            $key      = (string) $q['key'];
            $required = ($q['required'] ?? true) === true;
            $raw      = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';

            if ($raw === '') {
                if ($required) {
                    $errors[$key] = 'This question is required.';
                }
                $answers[$key] = '';
                continue;
            }

            if (($q['type'] ?? '') === 'textarea') {
                $max = (int) ($q['max'] ?? 2000);
                if (mb_strlen($raw) > $max) {
                    $errors[$key] = 'Please keep this under ' . $max . ' characters.';
                    $raw = mb_substr($raw, 0, $max);
                }
                $answers[$key] = $raw;
                continue;
            }

            // Fixed choice: anything off the list is rejected.
            $options = self::optionsFor($q);
            if (!array_key_exists($raw, $options)) {
                $errors[$key] = 'Choose one of the listed answers.';
                $raw = '';
            }
            $answers[$key] = $raw;
        }

        return ['answers' => $answers, 'errors' => $errors];
    }

    /** The human-readable answer for one question, or '' when unanswered. */
    public static function answerLabel(array $question, array $answers): string
    {
        $value = (string) ($answers[(string) $question['key']] ?? '');
        if ($value === '') {
            return '';
        }
        $options = self::optionsFor($question);
        return $options === [] ? $value : (string) ($options[$value] ?? $value);
    }

    // ------------------------------------------------------------- persistence

    /** This learner's request for a course, or null. */
    public static function forUser(int $userId, int $courseId): ?array
    {
        $row = Database::run(
            'SELECT * FROM course_access_requests WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /**
     * course_id => status for every request this learner has made.
     *
     * @return array<int, string>
     */
    public static function statusMap(int $userId): array
    {
        $out = [];
        foreach (Database::run(
            'SELECT course_id, status FROM course_access_requests WHERE user_id = ?',
            [$userId]
        )->fetchAll() as $row) {
            $out[(int) $row['course_id']] = (string) $row['status'];
        }
        return $out;
    }

    /**
     * Requests for one course, newest first. Caller must check the viewer
     * may manage the course.
     *
     * @return array<int, array>
     */
    public static function listForCourse(int $courseId, ?string $status = null): array
    {
        // Joined with the decider, to show who signed it off.
        $sql    = 'SELECT r.*, u.username, u.full_name, u.email,
                          d.username AS decided_by_username
                   FROM course_access_requests r
                   JOIN users u ON u.id = r.user_id
                   LEFT JOIN users d ON d.id = r.decided_by
                   WHERE r.course_id = ?';
        $params = [$courseId];
        if ($status !== null) {
            $sql .= ' AND r.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY r.submitted_at DESC';

        return array_map([self::class, 'hydrate'], Database::run($sql, $params)->fetchAll());
    }

    /** Decode the stored answers JSON into the row. */
    private static function hydrate(array $row): array
    {
        $decoded = json_decode((string) ($row['answers'] ?? ''), true);
        $row['answers'] = is_array($decoded) ? $decoded : [];
        return $row;
    }

    /**
     * Whether this learner may submit a request now. A pending request blocks
     * another; a declined one reopens after a cooling-off period.
     *
     * @return array{allowed: bool, reason: string}
     */
    public static function submissionWindow(?array $existing): array
    {
        if ($existing === null) {
            return ['allowed' => true, 'reason' => ''];
        }
        $status = (string) $existing['status'];
        if ($status === 'pending') {
            return ['allowed' => false, 'reason' => 'Your application is already in review.'];
        }
        if ($status === 'approved') {
            return ['allowed' => false, 'reason' => 'Your application was approved.'];
        }

        $decided = Database::epoch((string) ($existing['decided_at'] ?? ''));
        $reopen  = ($decided ?? 0) + (self::REAPPLY_DAYS * 86400);
        if ($decided !== null && time() < $reopen) {
            return [
                'allowed' => false,
                'reason'  => 'You can apply again after ' . date('M j, Y', $reopen) . '.',
            ];
        }
        return ['allowed' => true, 'reason' => ''];
    }

    /**
     * Record a request and alert the reviewers. Caller validates the answers
     * and the course. Returns false when the learner may not submit now.
     *
     * @param array<string, string> $answers
     * @param array<string, mixed>  $course
     */
    public static function submit(int $userId, array $course, array $answers): bool
    {
        $courseId = (int) $course['id'];
        $existing = self::forUser($userId, $courseId);
        if (!self::submissionWindow($existing)['allowed']) {
            return false;
        }

        Database::run(
            "INSERT INTO course_access_requests (course_id, user_id, status, answers)
             VALUES (?, ?, 'pending', ?)
             ON DUPLICATE KEY UPDATE status = 'pending', answers = VALUES(answers),
                     submitted_at = NOW(), decided_at = NULL, decided_by = NULL",
            [$courseId, $userId, json_encode($answers, JSON_UNESCAPED_SLASHES)]
        );
        AuditLog::record('course_access_request', $userId, 'course', $courseId);

        NotificationService::accessRequestSubmitted($userId, $course, $answers);
        return true;
    }

    /**
     * Approve or decline a request, scoped to the course the caller manages.
     * Approving enrolls the learner.
     */
    public static function decide(int $requestId, int $courseId, string $decision, int $actorId): bool
    {
        if (!in_array($decision, ['approved', 'declined'], true)) {
            return false;
        }
        $row = Database::run(
            'SELECT * FROM course_access_requests WHERE id = ? AND course_id = ?',
            [$requestId, $courseId]
        )->fetch();
        if (!$row) {
            return false;
        }

        Database::run(
            'UPDATE course_access_requests SET status = ?, decided_at = NOW(), decided_by = ?
             WHERE id = ? AND course_id = ?',
            [$decision, $actorId, $requestId, $courseId]
        );
        AuditLog::record(
            'course_access_' . $decision,
            $actorId,
            'course',
            $courseId,
            'user=' . (int) $row['user_id']
        );

        if ($decision === 'declined' && (string) $row['status'] !== 'declined') {
            $course = CourseService::getById($courseId);
            if ($course !== null) {
                NotificationService::accessRequestDeclined(
                    (int) $row['user_id'],
                    $course,
                    (string) (Database::epoch((string) ($row['submitted_at'] ?? '')) ?? 0)
                );
            }
        }

        if ($decision === 'approved') {
            // enroll() is told not to send its own email; the approval note
            // goes out here instead.
            EnrollmentService::enroll((int) $row['user_id'], $courseId, $actorId, false);
            $course = CourseService::getById($courseId);
            if ($course !== null) {
                NotificationService::accessRequestApproved((int) $row['user_id'], $course);
            }
        }
        return true;
    }

    /**
     * Close a pending request because the learner was enrolled another way
     * (called from EnrollmentService::enroll()). Returns true when one was
     * closed.
     */
    public static function resolveOnEnroll(int $userId, int $courseId, ?int $actorId): bool
    {
        $rows = Database::run(
            "UPDATE course_access_requests
                SET status = 'approved', decided_at = NOW(), decided_by = ?
              WHERE course_id = ? AND user_id = ? AND status = 'pending'",
            [$actorId, $courseId, $userId]
        )->rowCount();
        if ($rows > 0) {
            AuditLog::record('course_access_approved', $actorId, 'course', $courseId, 'user=' . $userId);
        }
        return $rows > 0;
    }
}
