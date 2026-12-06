<?php
/**
 * Ready-made application forms for course access requests, and the labels of
 * the two fixed forms that existed before the form became editable.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AccessFormTemplates
{
    public const NEUTRAL    = 'neutral';
    public const MENTORSHIP = 'mentorship';

    /** @var array<string, string> template id => name shown in the editor */
    public const NAMES = [
        self::NEUTRAL    => 'Neutral default',
        self::MENTORSHIP => 'Cybersecurity mentorship',
    ];

    /** @var array<string, string> stored value => label, as the fixed forms saved them */
    private const FAMILIARITY = [
        'none'         => 'No experience',
        'basic'        => 'Basic: I can find my way around',
        'intermediate' => 'Intermediate: comfortable day to day',
        'advanced'     => 'Advanced: I support and troubleshoot for others',
        'expert'       => 'Expert: I design, automate, and lead the work',
    ];

    private const SCALE_HELP = 'Rate your own experience in each area from 0 (no exposure) to 10 (expert). '
        . 'There is no wrong answer: this tells us where to start you.';

    /**
     * The questions of one template, in order, or null for an unknown id.
     * Each: key, section, type, label, help, required, choices.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function questions(string $template): ?array
    {
        return match ($template) {
            self::NEUTRAL    => self::neutral(),
            self::MENTORSHIP => self::mentorship(),
            default          => null,
        };
    }

    /** @return array<int, array<string, mixed>> */
    private static function neutral(): array
    {
        return [
            self::q('reason', 'Why this course', 'textarea', 'Why do you want to enroll in this course?',
                'What brought you here, and why now?'),
            self::q('accomplish', 'Why this course', 'textarea', 'What do you want to accomplish?',
                'The role, skills, or certification you are working toward.'),
            self::q('experience', 'Your background', 'textarea',
                'What experience do you already have with this subject?',
                'Related work, study, or self-teaching. "None yet" is a fine answer.'),
            self::q('commit_hours', 'Time commitment', 'yesno',
                'Can you commit the time this course needs every week?'),
            self::q('notes', 'Anything else', 'textarea', 'Anything else we should know?', '', false),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function mentorship(): array
    {
        $levels  = array_values(self::FAMILIARITY);
        $domains = 'Security domain experience';

        return [
            self::q('reason', 'Why this course', 'textarea', 'Why do you want to enroll in this course?',
                'What brought you here, and why now?'),
            self::q('accomplish', 'Why this course', 'textarea', 'What do you want to accomplish?',
                'The role, skills, or certification you are working toward.'),
            self::q('windows_admin', 'Your background', 'choice',
                'How familiar are you with Microsoft Windows administration?', '', true, $levels),
            self::q('linux_cli', 'Your background', 'choice',
                'How familiar are you with working in the Linux command line?', '', true, $levels),
            self::q('domain_red_team', $domains, 'scale', 'Red Team', self::SCALE_HELP),
            self::q('domain_offensive', $domains, 'scale', 'Offensive Security'),
            self::q('domain_grc', $domains, 'scale', 'Governance, Risk, and Compliance (GRC)'),
            self::q('domain_cloud', $domains, 'scale', 'Cloud Security'),
            self::q('domain_ai_governance', $domains, 'scale', 'AI Governance'),
            self::q('commit_hours', 'Time commitment', 'yesno',
                'Can you commit 5 to 10 hours of coursework every week?'),
            self::q('commit_meetings', 'Time commitment', 'yesno',
                'Will you attend the required weekly instructor-led meeting, with your camera on?'),
            self::q('notes', 'Anything else', 'textarea', 'Anything else we should know?', '', false),
        ];
    }

    /**
     * @param string[] $choices
     * @return array<string, mixed>
     */
    private static function q(
        string $key,
        string $section,
        string $type,
        string $label,
        string $help = '',
        bool $required = true,
        array $choices = []
    ): array {
        return [
            'key' => $key, 'section' => $section, 'type' => $type, 'label' => $label, 'help' => $help,
            'required' => $required, 'enabled' => true, 'choices' => $choices,
        ];
    }

    /**
     * The questions an application stored without a snapshot was answered
     * with. Both fixed forms saved every key, so the keys tell them apart.
     *
     * @param array<string, mixed> $answers
     * @return array<int, array<string, mixed>>
     */
    public static function legacyQuestions(array $answers): array
    {
        $first = array_key_exists('windows_admin', $answers)
            || array_key_exists('linux_cli', $answers)
            || array_key_exists('commit_meetings', $answers);

        return $first ? self::mentorship() : self::neutral();
    }

    /** The readable form of a value the fixed forms stored for one question. */
    public static function legacyAnswer(array $question, string $value): string
    {
        if ($value === '') {
            return '';
        }
        return match ((string) $question['type']) {
            'choice' => self::FAMILIARITY[$value] ?? $value,
            'yesno'  => ['yes' => 'Yes', 'no' => 'No'][$value] ?? $value,
            'scale'  => $value . match ($value) {
                '0'     => ' - no exposure',
                '10'    => ' - expert',
                default => '',
            },
            default  => $value,
        };
    }
}
