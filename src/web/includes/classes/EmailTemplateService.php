<?php
/**
 * Editable per-course email templates, with built-in defaults.
 *
 * Author: Tim Rice
 *
 * A template is plain text with {{placeholders}}, never HTML. A paragraph
 * whose placeholder resolves to nothing is dropped.
 */

declare(strict_types=1);

namespace Lms;

final class EmailTemplateService
{
    /** @var array<string, string> template key => label for the editor */
    public const KINDS = [
        'enroll'          => 'Enrollment email',
        'access_approved' => 'Approval email',
        'access_declined' => 'Decline email',
        'enrollment_open' => 'Enrollment reopened email',
    ];

    /**
     * Placeholders a template may use, with the editor's help text.
     *
     * @var array<string, string>
     */
    public const PLACEHOLDERS = [
        '{{first_name}}'     => 'First name, or the username when we have no name on file',
        '{{last_name}}'      => 'Last name, if we have one',
        '{{full_name}}'      => 'Full name, or the username',
        '{{course}}'         => 'Course title',
        '{{course_summary}}' => 'The course summary, on its own line',
        '{{start_date}}'     => 'Class start date. Blank until a class start date is set, and after it has passed',
        '{{site}}'           => 'The name of this site',
        '{{button}}'         => 'The button linking to the course. Put it on a line of its own',
    ];

    /**
     * The built-in wording for one template.
     *
     * @return array{subject: string, heading: string, body: string, button_label: string}
     */
    public static function defaults(string $kind): array
    {
        if ($kind === 'enrollment_open') {
            return [
                'subject'      => 'Enrollment is open again for {{course}}',
                'heading'      => 'A seat has opened up',
                'body'         => "Hi {{first_name}},\n\n"
                    . "You asked to hear when {{course}} was taking people again.  It is, as of now.\n\n"
                    . "{{course_summary}}\n\n"
                    . "Places are limited, so it is worth enrolling sooner rather than later.\n\n"
                    . "{{button}}\n\n"
                    . "This is the only email you will get about it.  We are not keeping you on a list.",
                'button_label' => 'Enroll now',
            ];
        }

        if ($kind === 'access_declined') {
            return [
                'subject'      => 'Your application to {{course}}',
                'heading'      => 'About your application',
                'body'         => "Hi {{first_name}},\n\n"
                    . "Thank you for applying to {{course}}. We have reviewed your application "
                    . "and are not able to offer you a place at this time.\n\n"
                    . "You are welcome to apply again later. The course page shows when "
                    . "applications reopen for you.\n\n"
                    . "{{button}}",
                'button_label' => 'View the course',
            ];
        }

        if ($kind === 'access_approved') {
            return [
                'subject'      => 'Your application to {{course}} was approved',
                'heading'      => 'Your application was approved',
                'body'         => "Hi {{first_name}},\n\n"
                    . "Good news: your application to {{course}} has been approved, "
                    . "and you are now enrolled.\n\n"
                    . "{{course_summary}}\n\n"
                    . "Class starts {{start_date}}. The coursework opens on that date, "
                    . "so there is nothing you need to do before then.\n\n"
                    . "{{button}}\n\n"
                    . "Welcome aboard.",
                'button_label' => 'View the course',
            ];
        }

        return [
            'subject'      => 'You are enrolled in {{course}}',
            'heading'      => 'You are enrolled',
            'body'         => "Hi {{first_name}},\n\n"
                . "You have been enrolled in {{course}}.\n\n"
                . "{{course_summary}}\n\n"
                . "{{button}}\n\n"
                . "Happy learning!",
            'button_label' => 'Start learning',
        ];
    }

    /**
     * One course's template: the saved one, or the default.
     *
     * @return array{is_enabled: bool, is_custom: bool, subject: string, heading: string,
     *               body: string, button_label: string}
     */
    public static function get(int $courseId, string $kind): array
    {
        $tpl = self::defaults($kind) + ['is_enabled' => true, 'is_custom' => false];
        if (!isset(self::KINDS[$kind])) {
            return $tpl;
        }

        $row = Database::run(
            'SELECT is_enabled, subject, heading, body, button_label
             FROM course_email_templates WHERE course_id = ? AND template_key = ?',
            [$courseId, $kind]
        )->fetch();
        if (!$row) {
            return $tpl;
        }

        return [
            'is_enabled'   => (int) $row['is_enabled'] === 1,
            'is_custom'    => true,
            'subject'      => (string) $row['subject'],
            'heading'      => (string) $row['heading'],
            'body'         => (string) $row['body'],
            'button_label' => (string) $row['button_label'],
        ];
    }

    /**
     * Save one course's wording. Blank fields fall back to the default.
     *
     * @param array<string, mixed> $fields subject, heading, body, button_label
     */
    public static function save(int $actorId, int $courseId, string $kind, array $fields, bool $enabled): bool
    {
        if (!isset(self::KINDS[$kind])) {
            return false;
        }
        $defaults = self::defaults($kind);
        $clean    = [];
        foreach (['subject' => 200, 'heading' => 120, 'body' => 20000, 'button_label' => 60] as $key => $max) {
            $value = trim((string) ($fields[$key] ?? ''));
            $clean[$key] = $value === '' ? $defaults[$key] : mb_substr($value, 0, $max);
        }
        // body is a TEXT column: 65,535 bytes.
        $clean['body'] = mb_strcut($clean['body'], 0, 65535);

        Database::run(
            'INSERT INTO course_email_templates
                 (course_id, template_key, is_enabled, subject, heading, body, button_label, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), subject = VALUES(subject),
                     heading = VALUES(heading), body = VALUES(body),
                     button_label = VALUES(button_label), updated_by = VALUES(updated_by)',
            [
                $courseId, $kind, $enabled ? 1 : 0,
                $clean['subject'], $clean['heading'], $clean['body'], $clean['button_label'], $actorId,
            ]
        );
        AuditLog::record('course_email_template', $actorId, 'course', $courseId, 'template=' . $kind
            . ' enabled=' . ($enabled ? '1' : '0'));
        return true;
    }

    public static function resetToDefault(int $actorId, int $courseId, string $kind): bool
    {
        if (!isset(self::KINDS[$kind])) {
            return false;
        }
        Database::run(
            'DELETE FROM course_email_templates WHERE course_id = ? AND template_key = ?',
            [$courseId, $kind]
        );
        AuditLog::record('course_email_template_reset', $actorId, 'course', $courseId, 'template=' . $kind);
        return true;
    }

    /**
     * Fill a template in for one learner on one course.
     *
     * @param array<string, mixed> $template a get() result
     * @param array<string, mixed> $user
     * @param array<string, mixed> $course
     * @return array{subject: string, heading: string, body_html: string}
     */
    public static function render(array $template, array $user, array $course, string $buttonHtml): array
    {
        $vars = self::variables($user, $course);

        return [
            'subject'   => self::fillText((string) $template['subject'], $vars),
            'heading'   => self::fillText((string) $template['heading'], $vars),
            'body_html' => self::fillBody((string) $template['body'], $vars, $buttonHtml),
        ];
    }

    /**
     * Placeholder values. A missing name falls back to the username.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $course
     * @return array<string, string>
     */
    private static function variables(array $user, array $course): array
    {
        $username = trim((string) ($user['username'] ?? ''));
        $full     = trim((string) ($user['full_name'] ?? ''));
        $first    = trim((string) ($user['first_name'] ?? ''));
        if ($first === '') {
            $first = $full !== '' ? (string) strtok($full, ' ') : $username;
        }

        // Null once the start date has passed, which drops its paragraph.
        $start = EnrollmentService::upcomingStart(
            (int) ($user['id'] ?? 0),
            (int) ($course['id'] ?? 0)
        );

        return [
            '{{first_name}}'     => $first,
            '{{last_name}}'      => trim((string) ($user['last_name'] ?? '')),
            '{{full_name}}'      => $full !== '' ? $full : $username,
            '{{course}}'         => (string) ($course['title'] ?? ''),
            '{{course_summary}}' => trim((string) ($course['summary'] ?? '')),
            '{{start_date}}'     => $start === null ? '' : fmtDateTime($start, 'F j, Y'),
            '{{site}}'           => appName(),
        ];
    }

    /**
     * Fill a one-line field (subject, heading).
     *
     * @param array<string, string> $vars
     */
    private static function fillText(string $text, array $vars): string
    {
        return trim(str_replace(array_keys($vars), array_values($vars), $text));
    }

    /**
     * The message body as HTML paragraphs.
     *
     * @param array<string, string> $vars
     */
    private static function fillBody(string $body, array $vars, string $buttonHtml): string
    {
        $paragraphs = preg_split('/\n[ \t]*\n/', str_replace("\r\n", "\n", $body)) ?: [];
        $out = '';

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            if ($paragraph === '{{button}}') {
                $out .= $buttonHtml;
                continue;
            }
            // Drop the paragraph if any placeholder it uses has no value.
            $empty = false;
            foreach ($vars as $token => $value) {
                if ($value === '' && str_contains($paragraph, $token)) {
                    $empty = true;
                    break;
                }
            }
            if ($empty) {
                continue;
            }

            // Escape the template text and each value; neither may carry markup.
            $html = e($paragraph);
            foreach ($vars as $token => $value) {
                $html = str_replace($token, e($value), $html);
            }
            // {{button}} inside a longer paragraph.
            $html = str_replace('{{button}}', $buttonHtml, $html);

            $style = $paragraph === '{{course_summary}}' ? ' style="color:#555;"' : '';
            $out  .= '<p' . $style . '>' . nl2br($html) . '</p>';
        }

        return $out;
    }
}
