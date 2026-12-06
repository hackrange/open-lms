<?php
/**
 * The application form of a course that takes access requests: its questions,
 * the editor's writes, the check of an applicant's answers, and the snapshot
 * that keeps a stored application readable after the form changes.
 *
 * Callers check CourseService::canManage() before any write here. Every write
 * is scoped to the course id, and a question is addressed by its key.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AccessFormService
{
    /** @var array<string, string> question type => name shown in the editor */
    public const TYPES = [
        'text'     => 'Short text',
        'textarea' => 'Long text',
        'choice'   => 'Single choice',
        'multi'    => 'Multiple choice',
        'scale'    => 'Scale, 0 to 10',
        'yesno'    => 'Yes or no',
    ];

    public const MAX_QUESTIONS  = 40;
    public const MAX_LABEL      = 300;
    public const MAX_HELP       = 500;
    public const MAX_SECTION    = 120;
    public const MAX_CHOICES    = 20;
    public const MAX_CHOICE_LEN = 200;

    /** Typed answers: characters the field accepts, and bytes the server stores. */
    public const TEXT_CHARS     = 250;
    public const TEXT_BYTES     = 1000;
    public const TEXTAREA_CHARS = 2000;
    public const TEXTAREA_BYTES = 8000;

    public const SCALE_MIN = 0;
    public const SCALE_MAX = 10;

    private const KEY_PATTERN = '/^[a-z0-9_]{1,32}$/';

    /** Whitespace, separators, invisible format characters and blank fillers, at either end. */
    private const EDGE_BLANKS = '/^[\s\p{Z}\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}]+|[\s\p{Z}\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}]+$/u';

    private const BAD_TEXT = 'That text holds characters that cannot be saved. Please type it again.';

    // ------------------------------------------------------------ definition

    /** Whether this course has its own stored form, rather than the default one. */
    public static function isCustom(array $course): bool
    {
        return (int) ($course['access_form_custom'] ?? 0) === 1;
    }

    /**
     * The course's questions in order, disabled ones included. A course that
     * never edited its form gets the neutral default.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function questions(array $course): array
    {
        if (!self::isCustom($course)) {
            return (array) AccessFormTemplates::questions(AccessFormTemplates::NEUTRAL);
        }
        $rows = Database::run(
            'SELECT qkey, section, label, help, qtype, choices, required, enabled
               FROM course_access_questions WHERE course_id = ? ORDER BY position, id',
            [(int) $course['id']]
        )->fetchAll();

        return array_map(static function (array $r): array {
            $choices = json_decode((string) ($r['choices'] ?? ''), true);
            return [
                'key'      => (string) $r['qkey'],
                'section'  => (string) $r['section'],
                'type'     => isset(self::TYPES[(string) $r['qtype']]) ? (string) $r['qtype'] : 'text',
                'label'    => (string) $r['label'],
                'help'     => (string) $r['help'],
                'required' => (int) $r['required'] === 1,
                'enabled'  => (int) $r['enabled'] === 1,
                'choices'  => is_array($choices) ? array_values(array_map('strval', $choices)) : [],
            ];
        }, $rows);
    }

    /**
     * The questions an applicant is asked.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function enabledQuestions(array $course): array
    {
        return array_values(array_filter(self::questions($course), static fn (array $q): bool => $q['enabled']));
    }

    /** One question of this course by key, or null. */
    public static function find(array $course, string $key): ?array
    {
        if (!preg_match(self::KEY_PATTERN, $key)) {
            return null;
        }
        foreach (self::questions($course) as $q) {
            if ($q['key'] === $key) {
                return $q;
            }
        }
        return null;
    }

    public static function hasChoices(string $type): bool
    {
        return $type === 'choice' || $type === 'multi';
    }

    // ---------------------------------------------------------------- editor

    /**
     * Clean and check the editor's fields for one question.
     *
     * @param array<string, mixed> $input raw $_POST
     * @return array{question: array<string, mixed>, error: string}
     */
    public static function checkQuestion(array $input): array
    {
        $badText = false;
        $line    = static function (mixed $v) use (&$badText): string {
            $clean = self::cleanLine($v);
            $badText = $badText || $clean === null;
            return $clean ?? '';
        };

        $q = [
            'label'    => $line($input['label'] ?? ''),
            'help'     => $line($input['help'] ?? ''),
            'section'  => $line($input['section'] ?? ''),
            'type'     => is_string($input['qtype'] ?? null) ? $input['qtype'] : '',
            'required' => !empty($input['required']),
            'enabled'  => !empty($input['enabled']),
            'choices'  => [],
        ];

        $rawChoices = is_string($input['choices'] ?? null) ? $input['choices'] : '';
        if (!mb_check_encoding($rawChoices, 'UTF-8')) {
            $badText    = true;
            $rawChoices = '';
        }
        foreach (preg_split('/\R/u', $rawChoices) ?: [] as $choice) {
            $choice = $line($choice);
            if ($choice !== '' && !in_array($choice, $q['choices'], true)) {
                $q['choices'][] = $choice;
            }
        }

        $error = '';
        if ($badText) {
            $error = self::BAD_TEXT;
        } elseif ($q['label'] === '') {
            $error = 'Enter the question.';
        } elseif (mb_strlen($q['label']) > self::MAX_LABEL) {
            $error = 'Keep the question under ' . self::MAX_LABEL . ' characters.';
        } elseif (mb_strlen($q['help']) > self::MAX_HELP) {
            $error = 'Keep the help text under ' . self::MAX_HELP . ' characters.';
        } elseif (mb_strlen($q['section']) > self::MAX_SECTION) {
            $error = 'Keep the section heading under ' . self::MAX_SECTION . ' characters.';
        } elseif (!isset(self::TYPES[$q['type']])) {
            $error = 'Choose an answer type from the list.';
        } elseif (self::hasChoices($q['type'])) {
            if (count($q['choices']) < 2) {
                $error = 'List at least two choices, one per line.';
            } elseif (count($q['choices']) > self::MAX_CHOICES) {
                $error = 'List no more than ' . self::MAX_CHOICES . ' choices.';
            } else {
                foreach ($q['choices'] as $choice) {
                    if (mb_strlen($choice) > self::MAX_CHOICE_LEN) {
                        $error = 'Keep each choice under ' . self::MAX_CHOICE_LEN . ' characters.';
                        break;
                    }
                }
            }
        }
        if ($error === '' && !self::hasChoices($q['type'])) {
            $q['choices'] = [];
        }

        return ['question' => $q, 'error' => $error];
    }

    /**
     * One line of editor text with control characters turned into spaces and
     * blank characters removed from both ends. A non-string counts as empty;
     * null means the text is not valid UTF-8.
     */
    public static function cleanLine(mixed $value): ?string
    {
        if (!is_string($value)) {
            return '';
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        return self::trimBlanks($value);
    }

    /** Trim that also removes non-breaking, zero-width and other invisible characters. */
    private static function trimBlanks(string $value): string
    {
        return (string) preg_replace(self::EDGE_BLANKS, '', $value);
    }

    /**
     * Add a question (empty key) or change one of this course's questions.
     * Returns an error message, or '' when saved.
     *
     * @param array<string, mixed> $input raw $_POST
     */
    public static function save(array $course, string $key, array $input, int $actorId): string
    {
        $checked = self::checkQuestion($input);
        if ($checked['error'] !== '') {
            return $checked['error'];
        }
        $q        = $checked['question'];
        $courseId = (int) $course['id'];
        $choices  = self::hasChoices($q['type']) ? self::json($q['choices']) : null;

        if ($key !== '' && self::find($course, $key) === null) {
            return 'That question is no longer on this form.';
        }

        $error = self::locked($courseId, static function () use ($course, $courseId, $key, $q, $choices): string {
            self::materialize($course);
            if ($key !== '') {
                if (!self::exists($courseId, $key)) {
                    return 'That question is no longer on this form.';
                }
                Database::run(
                    'UPDATE course_access_questions
                        SET section = ?, label = ?, help = ?, qtype = ?, choices = ?, required = ?, enabled = ?
                      WHERE course_id = ? AND qkey = ?',
                    [$q['section'], $q['label'], $q['help'], $q['type'], $choices,
                        $q['required'] ? 1 : 0, $q['enabled'] ? 1 : 0, $courseId, $key]
                );
                return '';
            }
            $count = (int) Database::run(
                'SELECT COUNT(*) FROM course_access_questions WHERE course_id = ?',
                [$courseId]
            )->fetchColumn();
            if ($count >= self::MAX_QUESTIONS) {
                return 'A form can hold up to ' . self::MAX_QUESTIONS . ' questions. Delete one to add another.';
            }
            $position = (int) Database::run(
                'SELECT COALESCE(MAX(position), 0) + 1 FROM course_access_questions WHERE course_id = ?',
                [$courseId]
            )->fetchColumn();
            Database::run(
                'INSERT INTO course_access_questions
                        (course_id, position, qkey, section, label, help, qtype, choices, required, enabled)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$courseId, $position, 'q' . bin2hex(random_bytes(8)), $q['section'], $q['label'], $q['help'],
                    $q['type'], $choices, $q['required'] ? 1 : 0, $q['enabled'] ? 1 : 0]
            );
            return '';
        });
        if ($error !== '') {
            return $error;
        }
        AuditLog::record('course_access_form_edit', $actorId, 'course', $courseId);
        return '';
    }

    /** Delete one of this course's questions. Stored applications keep their copy. */
    public static function delete(array $course, string $key, int $actorId): bool
    {
        if (self::find($course, $key) === null) {
            return false;
        }
        $courseId = (int) $course['id'];
        $deleted  = self::locked($courseId, static function () use ($course, $courseId, $key): bool {
            self::materialize($course);
            $gone = Database::run(
                'DELETE FROM course_access_questions WHERE course_id = ? AND qkey = ?',
                [$courseId, $key]
            )->rowCount() > 0;
            if ($gone) {
                self::renumber($courseId, self::orderedKeys($courseId));
            }
            return $gone;
        });
        if (!$deleted) {
            return false;
        }
        AuditLog::record('course_access_form_edit', $actorId, 'course', $courseId, 'delete');
        return true;
    }

    /** Move one of this course's questions one place up or down. */
    public static function move(array $course, string $key, string $direction, int $actorId): bool
    {
        if (self::find($course, $key) === null || !in_array($direction, ['up', 'down'], true)) {
            return false;
        }
        $courseId = (int) $course['id'];
        $moved    = self::locked($courseId, static function () use ($course, $courseId, $key, $direction): bool {
            self::materialize($course);
            $keys = self::orderedKeys($courseId);
            $from = array_search($key, $keys, true);
            $to   = $from === false ? -1 : $from + ($direction === 'up' ? -1 : 1);
            if ($from === false || $to < 0 || $to >= count($keys)) {
                return false;
            }
            [$keys[$from], $keys[$to]] = [$keys[$to], $keys[$from]];
            self::renumber($courseId, $keys);
            return true;
        });
        if (!$moved) {
            return false;
        }
        AuditLog::record('course_access_form_edit', $actorId, 'course', $courseId, 'reorder');
        return true;
    }

    /**
     * Replace the course's questions with a template. Stored applications are
     * not touched. Caller checks the typed confirmation.
     */
    public static function loadTemplate(array $course, string $template, int $actorId): bool
    {
        $questions = AccessFormTemplates::questions($template);
        if ($questions === null) {
            return false;
        }
        $courseId = (int) $course['id'];
        try {
            self::locked($courseId, static function () use ($courseId, $questions): void {
                Database::run('DELETE FROM course_access_questions WHERE course_id = ?', [$courseId]);
                self::insertAll($courseId, $questions);
                Database::run('UPDATE courses SET access_form_custom = 1 WHERE id = ?', [$courseId]);
            });
        } catch (\Throwable $e) {
            error_log('access form template load failed for course ' . $courseId . ': ' . $e->getMessage());
            return false;
        }
        AuditLog::record('course_access_form_edit', $actorId, 'course', $courseId, 'template=' . $template);
        return true;
    }

    /** Copy the form of one course onto a new course that has none. */
    public static function copyForm(array $from, int $toCourseId): void
    {
        if (!self::isCustom($from)) {
            return;
        }
        $questions = self::questions($from);
        self::locked($toCourseId, static function () use ($toCourseId, $questions): void {
            self::insertAll($toCourseId, $questions);
            Database::run('UPDATE courses SET access_form_custom = 1 WHERE id = ?', [$toCourseId]);
        });
    }

    /**
     * Run a write to a course's form in one transaction. The course row is
     * locked first, so writers to one form run one at a time and every count
     * and position read after it is current.
     */
    private static function locked(int $courseId, callable $write): mixed
    {
        $pdo   = Database::pdo();
        $outer = $pdo->inTransaction();
        if (!$outer) {
            $pdo->beginTransaction();
        }
        try {
            Database::run('SELECT id FROM courses WHERE id = ? FOR UPDATE', [$courseId])->fetchColumn();
            $result = $write();
            if (!$outer) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if (!$outer && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Store the default questions as rows the first time a course edits its
     * form. Call inside locked() only.
     */
    private static function materialize(array $course): void
    {
        if (self::isCustom($course)) {
            return;
        }
        $courseId = (int) $course['id'];
        // Claimed with one conditional update, so two first edits cannot both seed.
        $claimed = Database::run(
            'UPDATE courses SET access_form_custom = 1 WHERE id = ? AND access_form_custom = 0',
            [$courseId]
        )->rowCount();
        if ($claimed > 0) {
            self::insertAll($courseId, (array) AccessFormTemplates::questions(AccessFormTemplates::NEUTRAL));
        }
    }

    private static function exists(int $courseId, string $key): bool
    {
        return Database::run(
            'SELECT 1 FROM course_access_questions WHERE course_id = ? AND qkey = ?',
            [$courseId, $key]
        )->fetchColumn() !== false;
    }

    /** @return string[] the course's question keys in form order */
    private static function orderedKeys(int $courseId): array
    {
        return array_map('strval', Database::run(
            'SELECT qkey FROM course_access_questions WHERE course_id = ? ORDER BY position, id',
            [$courseId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @param string[] $keys every key of the course, in the order to store as 1..n */
    private static function renumber(int $courseId, array $keys): void
    {
        foreach (array_values($keys) as $i => $k) {
            Database::run(
                'UPDATE course_access_questions SET position = ? WHERE course_id = ? AND qkey = ?',
                [$i + 1, $courseId, $k]
            );
        }
    }

    /** @param array<int, array<string, mixed>> $questions */
    private static function insertAll(int $courseId, array $questions): void
    {
        $position = 0;
        foreach ($questions as $q) {
            $type = (string) $q['type'];
            Database::run(
                'INSERT IGNORE INTO course_access_questions
                        (course_id, position, qkey, section, label, help, qtype, choices, required, enabled)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$courseId, ++$position, (string) $q['key'], (string) $q['section'], (string) $q['label'],
                    (string) $q['help'], $type,
                    self::hasChoices($type) ? self::json((array) $q['choices']) : null,
                    !empty($q['required']) ? 1 : 0, !empty($q['enabled']) ? 1 : 0]
            );
        }
    }

    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ------------------------------------------------------------- applicant

    /**
     * Check an applicant's posted answers against the questions asked. A
     * choice is posted as its place in the list and stored as its text.
     * Anything posted under a key that was not asked is ignored.
     *
     * @param array<int, array<string, mixed>> $questions the enabled questions
     * @param mixed $posted the posted answer[] array
     * @return array{answers: array<string, string|string[]>, errors: array<string, string>}
     */
    public static function validateAnswers(array $questions, mixed $posted): array
    {
        $posted  = is_array($posted) ? $posted : [];
        $answers = [];
        $errors  = [];

        foreach ($questions as $q) {
            $key     = (string) $q['key'];
            $type    = (string) $q['type'];
            $raw     = $posted[$key] ?? '';
            $choices = (array) ($q['choices'] ?? []);
            $error   = '';

            if ($type === 'multi') {
                $picked = [];
                foreach (is_array($raw) ? $raw : [] as $index) {
                    $text = self::choiceAt($choices, $index);
                    if ($text === null) {
                        $error = 'Choose from the listed answers.';
                        continue;
                    }
                    $picked[$text] = true;
                }
                // Stored in the order the form lists them.
                $value = array_values(array_filter($choices, static fn ($c): bool => isset($picked[(string) $c])));
                $empty = $value === [];
            } else {
                $value = is_string($raw) ? $raw : '';
                if ($type === 'text' || $type === 'textarea') {
                    [$value, $error] = self::cleanText($value, $type);
                } elseif ($value !== '') {
                    $valid = match ($type) {
                        'choice' => self::choiceAt($choices, $value),
                        'scale'  => ctype_digit($value) && strlen($value) <= 2
                            && (int) $value >= self::SCALE_MIN && (int) $value <= self::SCALE_MAX
                            ? (string) (int) $value : null,
                        'yesno'  => in_array($value, ['yes', 'no'], true) ? $value : null,
                        default  => null,
                    };
                    $error = $valid === null ? 'Choose one of the listed answers.' : '';
                    $value = $valid ?? '';
                }
                $empty = $value === '';
            }

            if ($error === '' && $empty && !empty($q['required'])) {
                $error = 'This question is required.';
            }
            if ($error !== '') {
                $errors[$key] = $error;
            }
            $answers[$key] = $value;
        }

        return ['answers' => $answers, 'errors' => $errors];
    }

    /** The choice at a posted list position, or null when there is none. */
    private static function choiceAt(array $choices, mixed $index): ?string
    {
        if (!is_string($index) || !ctype_digit($index) || strlen($index) > 3) {
            return null;
        }
        return isset($choices[(int) $index]) ? (string) $choices[(int) $index] : null;
    }

    /**
     * @return array{0: string, 1: string} the cleaned text and an error or ''
     */
    private static function cleanText(string $value, string $type): array
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return ['', 'That answer holds characters that cannot be saved. Please type it again.'];
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = $type === 'text'
            ? (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value)
            : (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value);
        $value = self::trimBlanks($value);

        $bytes = $type === 'text' ? self::TEXT_BYTES : self::TEXTAREA_BYTES;
        $chars = $type === 'text' ? self::TEXT_CHARS : self::TEXTAREA_CHARS;
        if (mb_strlen($value, 'UTF-8') > $chars || strlen($value) > $bytes) {
            $cut = mb_strcut(mb_substr($value, 0, $chars, 'UTF-8'), 0, $bytes, 'UTF-8');
            return [$cut, 'Please keep this under ' . $chars . ' characters.'];
        }
        return [$value, ''];
    }

    /**
     * What is stored beside the answers: each question as it was asked.
     *
     * @param array<int, array<string, mixed>> $questions the enabled questions
     * @return array<int, array<string, mixed>>
     */
    public static function snapshot(array $questions): array
    {
        return array_map(static fn (array $q): array => [
            'key'     => (string) $q['key'],
            'section' => (string) $q['section'],
            'type'    => (string) $q['type'],
            'label'   => (string) $q['label'],
        ], array_values($questions));
    }

    // --------------------------------------------------------------- display

    /**
     * A stored application as rows to show: section heading, question, answer.
     * Read from the snapshot saved with it. An application from before
     * snapshots falls back to the labels of the fixed form it answered.
     *
     * @param array<string, mixed> $answers
     * @param array<int, mixed>|null $snapshot null for an application without one
     * @return array<int, array{section: string, label: string, answer: string}>
     */
    public static function displayRows(array $answers, ?array $snapshot): array
    {
        $rows = [];
        if ($snapshot === null) {
            foreach (AccessFormTemplates::legacyQuestions($answers) as $q) {
                $value  = $answers[(string) $q['key']] ?? '';
                $rows[] = [
                    'section' => (string) $q['section'],
                    'label'   => (string) $q['label'],
                    'answer'  => AccessFormTemplates::legacyAnswer($q, is_scalar($value) ? trim((string) $value) : ''),
                ];
            }
            return $rows;
        }

        foreach ($snapshot as $q) {
            if (!is_array($q) || !is_string($q['key'] ?? null)) {
                continue;
            }
            $value = $answers[$q['key']] ?? '';
            if (is_array($value)) {
                $answer = implode("\n", array_filter($value, 'is_string'));
            } else {
                $answer = is_scalar($value) ? (string) $value : '';
                if ($answer !== '' && ($q['type'] ?? '') === 'scale') {
                    $answer .= ' out of ' . self::SCALE_MAX;
                } elseif (($q['type'] ?? '') === 'yesno') {
                    $answer = ['yes' => 'Yes', 'no' => 'No'][$answer] ?? $answer;
                }
            }
            $rows[] = [
                'section' => (string) ($q['section'] ?? ''),
                'label'   => (string) ($q['label'] ?? ''),
                'answer'  => $answer,
            ];
        }
        return $rows;
    }
}
