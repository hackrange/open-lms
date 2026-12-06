<?php
/**
 * Course authoring for the MCP endpoint. Each method takes the acting user
 * first and resolves courses through CourseService::canManage; "not yours"
 * answers exactly like "not found". Nothing here can publish.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AuthoringApi
{
    private const LESSON_TYPES = ['text', 'quiz', 'exam', 'survey', 'assignment'];
    private const MAX_BODY      = 400000;
    private const MAX_QUESTIONS = 200;
    private const MAX_TERMS     = 300;

    // ------------------------------------------------------------- reading
    public static function listMyCourses(int $uid): array
    {
        $out = [];
        foreach (CourseService::listManageable($uid) as $c) {
            if (CourseService::canManage($uid, $c)) {
                $out[] = self::courseSummary($c);
            }
        }
        return ['courses' => $out];
    }

    public static function getCourse(int $uid, array $a): array
    {
        $course   = self::course($uid, $a);
        $chapters = [];
        foreach (ChapterService::listByCourse((int) $course['id']) as $ch) {
            $lessons = [];
            foreach (LessonService::listByChapter((int) $ch['id']) as $l) {
                $lessons[] = [
                    'lesson' => LessonService::publicId($l),
                    'title'  => (string) $l['title'],
                    'type'   => (string) $l['lesson_type'],
                    'status' => (string) $l['status'],
                ];
            }
            $chapters[] = ['chapter_id' => (int) $ch['id'], 'title' => (string) $ch['title'], 'lessons' => $lessons];
        }
        return self::courseSummary($course) + [
            'description' => (string) ($course['description'] ?? ''),
            'chapters'    => $chapters,
            'glossary_terms' => GlossaryService::countForCourse((int) $course['id']),
        ];
    }

    public static function getLesson(int $uid, array $a): array
    {
        [$lesson] = self::lesson($uid, $a);
        $content  = LessonService::content($lesson);
        $type     = (string) $lesson['lesson_type'];
        $out = [
            'lesson' => LessonService::publicId($lesson),
            'title'  => (string) $lesson['title'],
            'type'   => $type,
            'status' => (string) $lesson['status'],
        ];
        if (isset($content['body'])) {
            $out['body_html'] = (string) $content['body'];
        }
        if (in_array($type, ['quiz', 'exam', 'survey', 'assignment'], true)) {
            $out['settings']  = array_intersect_key($content, array_flip(
                ['attempts_allowed', 'pass_score', 'show_correct', 'time_limit_minutes', 'shuffle', 'questions_to_ask', 'one_per_page', 'description', 'allow_file']
            ));
            $out['questions'] = [];
            foreach (AssessmentService::listQuestions((int) $lesson['id']) as $q) {
                $row = ['type' => (string) $q['qtype'], 'prompt' => (string) $q['prompt'], 'points' => (float) $q['points']];
                if (AssessmentService::isChoice((string) $q['qtype'])) {
                    $row['options'] = array_map(
                        static fn ($o) => ['label' => (string) $o['label'], 'correct' => (bool) $o['is_correct']],
                        (array) ($q['options'] ?? [])
                    );
                }
                $out['questions'][] = $row;
            }
        }
        if (isset($content['lab'])) {
            $out['has_lab'] = true;
        }
        return $out;
    }

    // ------------------------------------------------------------- writing
    public static function createCourse(int $uid, array $a): array
    {
        if (!Acl::hasPermission($uid, 'course.create')) {
            throw new McpToolError('Your account cannot create courses. An administrator can give you the Instructor (course author) role.');
        }
        $title   = self::text($a, 'title', 3, 200);
        $summary = self::text($a, 'summary', 0, 500, false);
        $id      = CourseService::create($uid, $title, $summary);
        return self::courseSummary(CourseService::getById($id) ?? [])
            + ['note' => 'Created as a draft. Only an administrator can publish it.'];
    }

    public static function updateCourse(int $uid, array $a): array
    {
        $course = self::course($uid, $a);
        // Unnamed fields keep their value; status is never changed here.
        $fields = [
            'title'                     => array_key_exists('title', $a) ? self::text($a, 'title', 3, 200) : (string) $course['title'],
            'summary'                   => array_key_exists('summary', $a) ? self::text($a, 'summary', 0, 500, false) : (string) ($course['summary'] ?? ''),
            'description'               => array_key_exists('description', $a) ? self::text($a, 'description', 0, 20000, false) : (string) ($course['description'] ?? ''),
            'status'                    => (string) $course['status'],
            'visibility'                => (string) ($course['visibility'] ?? 'restricted'),
            'issues_certificate'        => !empty($course['issues_certificate']),
            'certificate_hours'         => $course['certificate_hours'] ?? null,
            'require_assessment_pass'   => !empty($course['require_assessment_pass']),
            'allow_self_enroll'         => !empty($course['allow_self_enroll']),
            'allow_access_request'      => !empty($course['allow_access_request']),
            'enrollment_open'           => !empty($course['enrollment_open']),
            'enrollment_closed_message' => (string) ($course['enrollment_closed_message'] ?? ''),
        ];
        CourseService::update($uid, (int) $course['id'], $fields);
        return self::courseSummary(CourseService::getById((int) $course['id']) ?? []);
    }

    public static function addChapter(int $uid, array $a): array
    {
        $course = self::course($uid, $a);
        $id     = ChapterService::create((int) $course['id'], self::text($a, 'title', 1, 200));
        AuditLog::record('mcp_chapter_create', $uid, 'course', (int) $course['id']);
        return ['chapter_id' => $id];
    }

    public static function addLesson(int $uid, array $a): array
    {
        $course  = self::course($uid, $a);
        $chapter = ChapterService::getById((int) ($a['chapter_id'] ?? 0));
        if ($chapter === null || (int) $chapter['course_id'] !== (int) $course['id']) {
            throw new McpToolError('That chapter is not in this course. Call get_course to list its chapters.');
        }
        $type = (string) ($a['type'] ?? 'text');
        if (!in_array($type, self::LESSON_TYPES, true)) {
            throw new McpToolError('type must be one of: ' . implode(', ', self::LESSON_TYPES) . '. Other lesson types are made in the web editor.');
        }
        $title = self::text($a, 'title', 1, 200);
        $id    = LessonService::createWithContent((int) $chapter['id'], (int) $course['id'], $title, $type, self::lessonContent($type, $a, []));
        AuditLog::record('mcp_lesson_create', $uid, 'lesson', $id);
        return ['lesson' => LessonService::publicId(LessonService::getById($id) ?? ['id' => $id]), 'status' => 'draft'];
    }

    public static function updateLesson(int $uid, array $a): array
    {
        [$lesson] = self::lesson($uid, $a);
        self::mustBeDraft($lesson);
        $type = (string) $lesson['lesson_type'];
        if (!in_array($type, self::LESSON_TYPES, true)) {
            throw new McpToolError('A ' . $type . ' lesson can only be changed in the web editor.');
        }
        $title   = array_key_exists('title', $a) ? self::text($a, 'title', 1, 200) : (string) $lesson['title'];
        $content = self::lessonContent($type, $a, LessonService::content($lesson));
        LessonService::update((int) $lesson['id'], $title, $content, 'draft');
        AuditLog::record('mcp_lesson_update', $uid, 'lesson', (int) $lesson['id']);
        return ['lesson' => LessonService::publicId($lesson), 'status' => 'draft'];
    }

    public static function setQuizQuestions(int $uid, array $a): array
    {
        [$lesson] = self::lesson($uid, $a);
        self::mustBeDraft($lesson);
        $type = (string) $lesson['lesson_type'];
        if (!in_array($type, ['quiz', 'exam', 'survey', 'assignment'], true)) {
            throw new McpToolError('Questions belong to quiz, exam, survey and assignment lessons.');
        }
        $lid = (int) $lesson['id'];
        // Existing answers point at these questions; replacing them would
        // break regrading.
        if ((int) Database::run('SELECT COUNT(*) FROM assessment_submissions WHERE lesson_id = ?', [$lid])->fetchColumn() > 0) {
            throw new McpToolError('Learners have already answered this lesson, so its questions can only be changed in the web editor.');
        }
        $questions = $a['questions'] ?? null;
        if (!is_array($questions) || $questions === [] || count($questions) > self::MAX_QUESTIONS) {
            throw new McpToolError('questions must be a list of 1 to ' . self::MAX_QUESTIONS . ' items.');
        }
        $clean = [];
        foreach (array_values($questions) as $i => $q) {
            $clean[] = self::question(is_array($q) ? $q : [], $i + 1, $type);
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            foreach (AssessmentService::listQuestions($lid) as $old) {
                AssessmentService::deleteQuestion((int) $old['id']);
            }
            foreach ($clean as $q) {
                $qid = AssessmentService::addQuestion($lid, $q['type'], $q['prompt'], $q['points']);
                if ($q['options'] !== []) {
                    AssessmentService::setOptions($qid, $q['options']);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        AuditLog::record('mcp_questions_set', $uid, 'lesson', $lid, (string) count($clean));
        return ['lesson' => LessonService::publicId($lesson), 'questions' => count($clean)];
    }

    public static function setGlossaryTerms(int $uid, array $a): array
    {
        $course = self::course($uid, $a);
        $terms  = $a['terms'] ?? null;
        if (!is_array($terms) || $terms === [] || count($terms) > self::MAX_TERMS) {
            throw new McpToolError('terms must be a list of 1 to ' . self::MAX_TERMS . ' items.');
        }
        $cid   = (int) $course['id'];
        $saved = 0;
        $errors = [];
        foreach (array_values($terms) as $t) {
            $term = trim((string) (is_array($t) ? ($t['term'] ?? '') : ''));
            // Existing terms are updated in place.
            $existing = Database::run('SELECT id FROM course_glossary WHERE course_id = ? AND term = ?', [$cid, $term])->fetchColumn();
            $msg = GlossaryService::save(
                $cid,
                $existing !== false ? (int) $existing : null,
                $term,
                (string) (is_array($t) ? ($t['aliases'] ?? '') : ''),
                (string) (is_array($t) ? ($t['definition'] ?? '') : ''),
                $uid
            );
            if ($msg === '') {
                $saved++;
            } else {
                $errors[] = $msg;
            }
        }
        return ['saved' => $saved, 'failed' => count($errors), 'errors' => array_slice($errors, 0, 20)];
    }

    // ------------------------------------------------------------- helpers
    /** The course named by its public id, if this user may manage it. */
    private static function course(int $uid, array $a): array
    {
        $id     = (string) ($a['course'] ?? '');
        $course = preg_match('/^[a-f0-9]{16,64}$/', $id) === 1 ? CourseService::getByPublicId($id) : null;
        if ($course === null || !CourseService::canManage($uid, $course)) {
            throw new McpToolError('Course not found. Call list_my_courses for the courses you can manage.');
        }
        return $course;
    }

    /** @return array{0: array, 1: array} the lesson and its course */
    private static function lesson(int $uid, array $a): array
    {
        $id     = (string) ($a['lesson'] ?? '');
        $lesson = preg_match('/^[a-f0-9]{16,64}$/', $id) === 1 ? LessonService::getByPublicId($id) : null;
        $course = $lesson !== null ? CourseService::getById((int) $lesson['course_id']) : null;
        if ($lesson === null || $course === null || !CourseService::canManage($uid, $course)) {
            throw new McpToolError('Lesson not found. Call get_course to list the lessons of a course you manage.');
        }
        return [$lesson, $course];
    }

    /** Published lessons are read-only here. */
    private static function mustBeDraft(array $lesson): void
    {
        if ((string) $lesson['status'] === 'published') {
            throw new McpToolError('This lesson is published. Set it back to Draft in the web editor before changing it here.');
        }
    }

    private static function courseSummary(array $c): array
    {
        return [
            'course'  => $c !== [] ? CourseService::publicId($c) : '',
            'title'   => (string) ($c['title'] ?? ''),
            'summary' => (string) ($c['summary'] ?? ''),
            'status'  => (string) ($c['status'] ?? 'draft'),
        ];
    }

    private static function text(array $a, string $key, int $min, int $max, bool $required = true): string
    {
        $v = $a[$key] ?? '';
        if (!is_string($v)) {
            throw new McpToolError($key . ' must be text.');
        }
        $v = trim($v);
        if (($required || $v !== '') && mb_strlen($v) < $min) {
            throw new McpToolError($key . ' needs at least ' . $min . ' characters.');
        }
        if (mb_strlen($v) > $max) {
            throw new McpToolError($key . ' is too long (' . $max . ' characters at most).');
        }
        return $v;
    }

    /** Build a lesson's stored content from tool arguments, on top of what is there. */
    private static function lessonContent(string $type, array $a, array $current): array
    {
        $s = is_array($a['settings'] ?? null) ? $a['settings'] : [];
        $int = static fn (string $k, int $def, int $lo, int $hi): int =>
            max($lo, min($hi, (int) ($s[$k] ?? ($current[$k] ?? $def))));
        $flag = static fn (string $k, bool $def): bool => (bool) ($s[$k] ?? ($current[$k] ?? $def));

        switch ($type) {
            case 'text':
                $body = array_key_exists('body_html', $a) ? $a['body_html'] : ($current['body'] ?? '');
                if (!is_string($body) || strlen($body) > self::MAX_BODY) {
                    throw new McpToolError('body_html must be text of at most ' . self::MAX_BODY . ' bytes.');
                }
                // Same sanitizer as the lesson editor.
                return ['body' => HtmlSanitizer::clean($body), 'format' => 'html'] + $current;
            case 'quiz':
            case 'exam':
                return [
                    'attempts_allowed'   => $int('attempts_allowed', 0, 0, 100),
                    'pass_score'         => $int('pass_score', 70, 0, 100),
                    'show_correct'       => $flag('show_correct', true),
                    // Only exams are timed.
                    'time_limit_minutes' => $type === 'exam' ? $int('time_limit_minutes', 0, 0, 600) : 0,
                    'shuffle'            => $flag('shuffle', false),
                    'questions_to_ask'   => $int('questions_to_ask', 0, 0, self::MAX_QUESTIONS),
                    'one_per_page'       => $flag('one_per_page', false),
                ] + $current;
            case 'survey':
                $d = (string) ($s['description'] ?? ($current['description'] ?? ''));
                return ['description' => mb_substr($d, 0, 5000)] + $current;
            default: // assignment
                return ['attempts_allowed' => $int('attempts_allowed', 1, 0, 100), 'allow_file' => $flag('allow_file', false)] + $current;
        }
    }

    /** Validate one question. Surveys have no right answers. */
    private static function question(array $q, int $n, string $lessonType): array
    {
        $type = (string) ($q['type'] ?? '');
        if (!isset(AssessmentService::QTYPES[$type])) {
            throw new McpToolError('Question ' . $n . ': type must be one of ' . implode(', ', array_keys(AssessmentService::QTYPES)) . '.');
        }
        $prompt = trim((string) ($q['prompt'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 4000) {
            throw new McpToolError('Question ' . $n . ': prompt must be 1 to 4000 characters of plain text.');
        }
        $points  = max(0.0, min(1000.0, (float) ($q['points'] ?? 1)));
        $options = [];
        if (AssessmentService::isChoice($type)) {
            foreach ((array) ($q['options'] ?? []) as $o) {
                $label = trim((string) (is_array($o) ? ($o['label'] ?? '') : ''));
                if ($label !== '' && mb_strlen($label) <= AssessmentService::OPTION_LABEL_MAX) {
                    $options[] = ['label' => $label, 'is_correct' => is_array($o) && !empty($o['correct'])];
                }
            }
            $right = count(array_filter($options, static fn ($o) => $o['is_correct']));
            if ($type === 'true_false' && count($options) !== 2) {
                throw new McpToolError('Question ' . $n . ': a true_false question needs exactly two options, True and False.');
            }
            if (count($options) < 2 || count($options) > 12) {
                throw new McpToolError('Question ' . $n . ': give 2 to 12 options.');
            }
            if ($lessonType !== 'survey') {
                if ($type !== 'multiple_choice' && $right !== 1) {
                    throw new McpToolError('Question ' . $n . ': mark exactly one option correct.');
                }
                if ($type === 'multiple_choice' && $right < 1) {
                    throw new McpToolError('Question ' . $n . ': mark at least one option correct.');
                }
            }
        }
        return ['type' => $type, 'prompt' => $prompt, 'points' => $points, 'options' => $options];
    }
}
