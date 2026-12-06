<?php
/**
 * The tools the MCP endpoint offers: their names, descriptions, argument
 * schemas, the token scope each needs, and the AuthoringApi method behind it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class McpTools
{
    private const ID = ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$'];

    /** @return array<string, array{scope:string, description:string, schema:array, call:callable}> */
    public static function all(): array
    {
        $obj = static fn (array $props, array $required = []): array => [
            'type' => 'object', 'properties' => $props === [] ? new \stdClass() : $props,
            'required' => $required, 'additionalProperties' => false,
        ];
        $course = ['course' => self::ID + ['description' => 'Course id from list_my_courses or create_course']];
        $lesson = ['lesson' => self::ID + ['description' => 'Lesson id from get_course or add_lesson']];
        $settings = ['settings' => ['type' => 'object', 'description' => 'Optional lesson settings. See guide topic course-structure.']];

        return [
            'get_authoring_guide' => [
                'scope' => 'course.read',
                'description' => 'Rules for building a course correctly. Call with topic "overview" first.',
                'schema' => $obj(['topic' => ['type' => 'string', 'enum' => McpGuide::TOPICS]], ['topic']),
                'call' => static fn (int $u, array $a) => ['topic' => (string) ($a['topic'] ?? ''), 'text' => McpGuide::topic((string) ($a['topic'] ?? ''))],
            ],
            'list_my_courses' => [
                'scope' => 'course.read',
                'description' => 'List the courses this instructor can manage.',
                'schema' => $obj([]),
                'call' => static fn (int $u, array $a) => AuthoringApi::listMyCourses($u),
            ],
            'get_course' => [
                'scope' => 'course.read',
                'description' => 'One course with its chapters and lessons.',
                'schema' => $obj($course, ['course']),
                'call' => [AuthoringApi::class, 'getCourse'],
            ],
            'get_lesson' => [
                'scope' => 'course.read',
                'description' => 'One lesson: its text, or its settings and questions.',
                'schema' => $obj($lesson, ['lesson']),
                'call' => [AuthoringApi::class, 'getLesson'],
            ],
            'create_course' => [
                'scope' => 'course.write',
                'description' => 'Create a new draft course. Only an administrator can publish it.',
                'schema' => $obj(['title' => ['type' => 'string'], 'summary' => ['type' => 'string']], ['title']),
                'call' => [AuthoringApi::class, 'createCourse'],
            ],
            'update_course' => [
                'scope' => 'course.write',
                'description' => 'Change a course title, summary or description. Fields left out keep their value.',
                'schema' => $obj($course + ['title' => ['type' => 'string'], 'summary' => ['type' => 'string'], 'description' => ['type' => 'string']], ['course']),
                'call' => [AuthoringApi::class, 'updateCourse'],
            ],
            'add_chapter' => [
                'scope' => 'course.write',
                'description' => 'Add a chapter at the end of a course. Returns chapter_id.',
                'schema' => $obj($course + ['title' => ['type' => 'string']], ['course', 'title']),
                'call' => [AuthoringApi::class, 'addChapter'],
            ],
            'add_lesson' => [
                'scope' => 'course.write',
                'description' => 'Add a draft lesson to a chapter. type is text, quiz, exam, survey or assignment. For text, send body_html.',
                'schema' => $obj($course + [
                    'chapter_id' => ['type' => 'integer'],
                    'title'      => ['type' => 'string'],
                    'type'       => ['type' => 'string', 'enum' => ['text', 'quiz', 'exam', 'survey', 'assignment']],
                    'body_html'  => ['type' => 'string', 'description' => 'Lesson text as HTML. See guide topic lesson-writing.'],
                ] + $settings, ['course', 'chapter_id', 'title', 'type']),
                'call' => [AuthoringApi::class, 'addLesson'],
            ],
            'update_lesson' => [
                'scope' => 'course.write',
                'description' => 'Change a draft lesson: title, body_html for a text lesson, or settings. A published lesson is refused.',
                'schema' => $obj($lesson + ['title' => ['type' => 'string'], 'body_html' => ['type' => 'string']] + $settings, ['lesson']),
                'call' => [AuthoringApi::class, 'updateLesson'],
            ],
            'set_quiz_questions' => [
                'scope' => 'course.write',
                'description' => 'Replace all questions of a quiz, exam, survey or assignment. See guide topic quiz-format.',
                'schema' => $obj($lesson + ['questions' => ['type' => 'array', 'items' => ['type' => 'object']]], ['lesson', 'questions']),
                'call' => [AuthoringApi::class, 'setQuizQuestions'],
            ],
            'set_glossary_terms' => [
                'scope' => 'course.write',
                'description' => 'Add or update glossary terms of a course. See guide topic glossary.',
                'schema' => $obj($course + ['terms' => ['type' => 'array', 'items' => ['type' => 'object']]], ['course', 'terms']),
                'call' => [AuthoringApi::class, 'setGlossaryTerms'],
            ],
        ];
    }
}
