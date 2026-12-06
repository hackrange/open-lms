<?php
/**
 * Transactional and reminder notifications, queued for the cron mail worker.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class NotificationService
{
    /** Notifications require working email and the admin toggle on. */
    public static function enabled(): bool
    {
        return MailService::isEnabled() && Settings::get('notifications_enabled', '1') === '1';
    }

    /** Absolute site URL for emailed links, no trailing slash. Empty means omit links. */
    public static function baseUrl(): string
    {
        // Admin-set value first, then the app's configured URL.
        $base = trim((string) Settings::get('app_base_url', ''));
        if ($base === '') {
            $base = (string) Config::get('app.url', '');
        }
        return rtrim($base, '/');
    }

    private static function link(string $path): string
    {
        $base = self::baseUrl();
        return $base === '' ? '' : $base . '/' . ltrim($path, '/');
    }

    /** Wrap body content in a simple branded, inline-styled shell. */
    private static function layout(string $heading, string $bodyHtml): string
    {
        $brand = theme()['brand_color'] ?? '#D71105';
        $app = e(appName());
        return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;color:#222;">'
            . '<div style="background:' . e($brand) . ';color:#fff;padding:16px 20px;border-radius:6px 6px 0 0;">'
            . '<strong style="font-size:18px;">' . $app . '</strong></div>'
            . '<div style="border:1px solid #eee;border-top:0;padding:20px;border-radius:0 0 6px 6px;">'
            . ($heading !== ''
                ? '<h2 style="margin:0 0 12px;font-size:20px;color:' . e($brand) . ';">' . e($heading) . '</h2>'
                : '')
            . $bodyHtml
            . '</div>'
            . '<p style="color:#999;font-size:12px;text-align:center;margin-top:14px;">'
            . 'You are receiving this because you have an account on ' . $app . '.</p>'
            . '</div>';
    }

    private static function button(string $url, string $label): string
    {
        if ($url === '') {
            return '';
        }
        $brand = theme()['brand_color'] ?? '#D71105';
        return '<p style="margin:22px 0;"><a href="' . e($url) . '" '
            . 'style="background:' . e($brand) . ';color:#fff;text-decoration:none;'
            . 'padding:10px 18px;border-radius:6px;display:inline-block;">' . e($label) . '</a></p>';
    }

    /**
     * Login email plus the personal email when one is on file, de-duplicated.
     *
     * @param array<string,mixed> $user
     * @return array<int, array{email:string, name:string}>
     */
    private static function alertRecipients(array $user): array
    {
        $name = self::displayName($user);
        $out  = [];
        foreach ([(string) ($user['email'] ?? ''), (string) ($user['personal_email'] ?? '')] as $addr) {
            $addr = strtolower(trim($addr));
            if ($addr !== '' && !isset($out[$addr])) {
                $out[$addr] = ['email' => $addr, 'name' => $name];
            }
        }
        return array_values($out);
    }

    /**
     * Queue one message to every address a user has. The address is appended
     * to the dedupe key because the queue's dedupe_key is UNIQUE.
     *
     * @param array<string,mixed> $user
     * @param array<int, mixed>   $attachments
     */
    private static function enqueueToUser(
        array $user,
        string $subject,
        string $html,
        string $dedupeBase,
        array $attachments = []
    ): void {
        foreach (self::alertRecipients($user) as $r) {
            MailQueue::enqueue(
                $r['email'],
                $r['name'],
                $subject,
                $html,
                $dedupeBase . ':' . $r['email'],
                $attachments
            );
        }
    }

    /**
     * Alert a user that their account was signed into from a new device/IP.
     *
     * @param array<string,mixed> $user
     */
    public static function newDeviceLogin(array $user, string $ip, string $userAgent): void
    {
        if (!MailService::isEnabled() || Settings::get('new_device_alert', '1') !== '1') {
            return;
        }
        $when = date('M j, Y g:i A T');
        $body = '<p>Your account was just signed into from a device or network we have not seen before.</p>'
            . '<table style="font-size:14px;margin:12px 0;">'
            . '<tr><td style="color:#666;padding:2px 10px 2px 0;">When</td><td>' . e($when) . '</td></tr>'
            . '<tr><td style="color:#666;padding:2px 10px 2px 0;">IP address</td><td>' . e($ip) . '</td></tr>'
            . '<tr><td style="color:#666;padding:2px 10px 2px 0;">Browser</td><td>' . e($userAgent !== '' ? $userAgent : 'Unknown') . '</td></tr>'
            . '</table>'
            . '<p>If this was you, no action is needed. If not, change your password immediately and contact an administrator.</p>';
        $html = self::layout('New sign-in to your account', $body);
        self::enqueueToUser($user, 'New sign-in to your account', $html,
            'newdevice:' . (int) $user['id'] . ':' . substr(md5($ip . '|' . $userAgent), 0, 12));
    }

    /**
     * Email a password-reset link to the login address only, never the personal one.
     *
     * @param array<string,mixed> $user
     */
    public static function passwordResetLink(array $user, string $rawToken): void
    {
        if (!MailService::isEnabled()) {
            return;
        }
        $url = self::link('auth/reset-password.php?token=' . urlencode($rawToken));
        if ($url === '') {
            return; // no base URL configured; cannot build a usable link
        }
        $mins = PasswordReset::ttlMinutes();
        if ($mins % 60 === 0) {
            $h = $mins / 60;
            $expiry = $h === 1 ? 'one hour' : ($h . ' hours');
        } else {
            $expiry = $mins . ' minutes';
        }
        $body = '<p>We received a request to reset the password for your account. Choose a new password using the'
            . ' button below. This link can be used once and expires in ' . e($expiry) . '.</p>'
            . self::button($url, 'Reset your password')
            . '<p style="color:#999;font-size:12px;">If you did not request this, you can safely ignore this email'
            . ' and your password will stay the same.</p>';
        $html = self::layout('Reset your password', $body);
        MailQueue::enqueue(
            (string) $user['email'],
            self::displayName($user),
            'Reset your password',
            $html,
            'pwreset:' . (int) $user['id'] . ':' . substr(hash('sha256', $rawToken), 0, 12)
        );
    }

    /**
     * Alert a user that two-factor authentication was turned off. $byAdmin
     * drops the "if this was not you" warning.
     *
     * @param array<string,mixed> $user
     */
    public static function twoFactorDisabled(array $user, bool $byAdmin = false): void
    {
        if (!MailService::isEnabled() || Settings::get('password_change_alert', '1') !== '1') {
            return;
        }
        $when = date('M j, Y g:i A T');
        $body = $byAdmin
            ? '<p>Two-factor authentication was turned off by the administrator on <strong>' . e($when) . '</strong>.</p>'
              . '<p>You can set it up again at any time from your profile.</p>'
            : '<p>Two-factor authentication was turned off on your account on <strong>' . e($when) . '</strong>.</p>'
              . '<p>If you did this, no action is needed. If you did not, your account may be compromised: '
              . 'contact an administrator immediately and re-enable two-factor authentication.</p>';
        $html = self::layout('Two-factor authentication disabled', $body);
        self::enqueueToUser($user, 'Two-factor authentication disabled', $html,
            '2fadisabled:' . (int) $user['id'] . ':' . time());
    }

    /**
     * Alert a user that their password was changed.
     *
     * @param array<string,mixed> $user
     */
    public static function passwordChanged(array $user): void
    {
        if (!MailService::isEnabled() || Settings::get('password_change_alert', '1') !== '1') {
            return;
        }
        $when = date('M j, Y g:i A T');
        $body = '<p>The password for your account was changed on <strong>' . e($when) . '</strong>.</p>'
            . '<p>If you made this change, you can ignore this message. If you did not, contact an administrator immediately, as your account may be compromised.</p>';
        $html = self::layout('Your password was changed', $body);
        self::enqueueToUser($user, 'Your password was changed', $html,
            'pwchange:' . (int) $user['id'] . ':' . time());
    }

    // --------------------------------------------------------------- events

    /**
     * Notify administrators of a new signup. Gated on signup_admin_notify,
     * not the learner notifications toggle.
     */
    public static function adminNewSignup(int $userId): void
    {
        if (!MailService::isEnabled() || Settings::get('signup_admin_notify', '0') !== '1') {
            return;
        }
        $user = UserService::getById($userId);
        if ($user === null) {
            return;
        }
        $recipients = self::adminRecipients(['signup_notify_email']);
        if ($recipients === []) {
            return;
        }

        $name  = self::displayName($user);
        $email = (string) ($user['email'] ?? '');
        $url   = self::link('admin/users.php?edit=' . $userId);
        $row   = static fn (string $k, string $v): string =>
            '<tr><td style="color:#666;padding:2px 12px 2px 0;">' . e($k) . '</td><td>' . e($v) . '</td></tr>';
        $body  = '<p>A new account has just signed up on ' . e(appName()) . '.</p>'
            . '<table style="border-collapse:collapse;margin:12px 0;">'
            . $row('Name', $name)
            . $row('Email', $email)
            . $row('Username', (string) ($user['username'] ?? ''))
            . '</table>'
            . self::button($url, 'View user');
        $html = self::layout('New user signup', $body);

        foreach ($recipients as $to) {
            MailQueue::enqueue($to, '', 'New signup: ' . $name, $html, 'signup_admin:' . $userId . ':' . $to);
        }
    }

    /**
     * Notify reviewers of an access request to an invitation-only course,
     * with the submitted survey.
     *
     * @param array<string, mixed>  $course
     * @param array<string, string> $answers survey key => stored answer
     */
    public static function accessRequestSubmitted(int $userId, array $course, array $answers): void
    {
        if (!MailService::isEnabled()) {
            return;
        }
        $recipients = self::adminRecipients(['access_request_notify_email', 'signup_notify_email']);
        if ($recipients === []) {
            return;
        }

        $user   = UserService::getById($userId);
        $name   = $user !== null ? self::displayName($user) : 'A learner';
        $title  = (string) ($course['title'] ?? 'a course');
        $cell   = static fn (string $label, string $value): string =>
            '<tr><td style="color:#666;padding:4px 14px 4px 0;vertical-align:top;">' . e($label)
            . '</td><td style="padding:4px 0;">' . nl2br(e($value)) . '</td></tr>';

        $body = '<p><strong>' . e($name) . '</strong> has requested access to <strong>'
            . e($title) . '</strong>.</p>'
            . '<table style="border-collapse:collapse;margin:12px 0;">'
            . $cell('Name', $name)
            . $cell('Email', (string) ($user['email'] ?? ''))
            . $cell('Username', (string) ($user['username'] ?? ''))
            . $cell('Submitted', date('M j, Y g:i A T'))
            . '</table>';

        // The survey, in definition order, grouped under its section headings.
        $section = '';
        foreach (AccessRequestService::questionsFor($answers) as $q) {
            if ((string) $q['section'] !== $section) {
                if ($section !== '') {
                    $body .= '</table>';
                }
                $section = (string) $q['section'];
                $body .= '<h3 style="font-size:15px;margin:20px 0 6px;">'
                    . e(AccessRequestService::SECTIONS[$section] ?? '') . '</h3>'
                    . '<table style="border-collapse:collapse;width:100%;">';
            }
            $answer = AccessRequestService::answerLabel($q, $answers);
            $body  .= $cell((string) $q['label'], $answer !== '' ? $answer : 'No answer');
        }
        $body .= '</table>';

        $body .= self::button(
            self::link('courses/people.php?c=' . CourseService::publicId($course)),
            'Review the request'
        );

        $html = self::layout('Course access request', $body);
        foreach ($recipients as $to) {
            MailQueue::enqueue(
                $to,
                '',
                'Access request: ' . $title . ' - ' . $name,
                $html,
                'access_req:' . (int) ($course['id'] ?? 0) . ':' . $userId . ':' . time() . ':' . $to
            );
        }
    }

    /**
     * The first setting holding a usable address list, else every active admin.
     *
     * @param list<string> $settingKeys
     * @return list<string>
     */
    private static function adminRecipients(array $settingKeys): array
    {
        foreach ($settingKeys as $key) {
            $configured = trim((string) Settings::get($key, ''));
            if ($configured === '') {
                continue;
            }
            $out = [];
            foreach (preg_split('/[,;\s]+/', $configured) ?: [] as $addr) {
                $addr = trim((string) $addr);
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $out[] = $addr;
                }
            }
            if ($out !== []) {
                return array_values(array_unique($out));
            }
        }
        $rows = Database::run(
            "SELECT DISTINCT u.email FROM users u
             JOIN user_acl_groups ug ON ug.user_id = u.id
             JOIN acl_groups g ON g.id = ug.group_id AND g.name = 'admin'
             WHERE u.is_active = 1 AND u.email <> ''"
        )->fetchAll(\PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $rows));
    }

    /**
     * Send a composed message to student groups, individuals, or both, once per
     * person. The body is sanitized here; the caller decides who the sender may
     * write to. Returns the number of messages enqueued.
     *
     * @param array<int, int>                  $groupIds    whole groups to write to
     * @param array<int, int>                  $userIds     individuals to write to
     * @param array<int, array<string, mixed>> $attachments from MailAttachmentService
     */
    public static function messageAudience(
        array $groupIds,
        array $userIds,
        string $subject,
        string $bodyHtml,
        ?int $actorId = null,
        array $attachments = []
    ): int {
        if (!MailService::isEnabled()) {
            return 0;
        }
        $subject = trim($subject);
        $bodyHtml = HtmlSanitizer::clean($bodyHtml);
        if ($subject === '' || trim(strip_tags($bodyHtml)) === '') {
            return 0;
        }

        // Keyed by user id so nobody is queued twice.
        $people = [];
        foreach ($groupIds as $groupId) {
            foreach (GroupService::listMembers((int) $groupId) as $m) {
                $people[(int) $m['user_id']] = $m;
            }
        }
        foreach ($userIds as $userId) {
            $u = UserService::getById((int) $userId);
            if ($u !== null) {
                $people[(int) $u['id']] = $u + ['user_id' => (int) $u['id']];
            }
        }

        // Unique per broadcast so the queue's dedupe never drops a re-send.
        $batch = bin2hex(random_bytes(4));

        // Sent as the author, so a reply reaches them and not the service mailbox.
        $sender = null;
        if ($actorId !== null) {
            $actor = UserService::getById($actorId);
            $addr  = strtolower(trim((string) ($actor['email'] ?? '')));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $sender = [
                    'email'    => $addr,
                    'name'     => self::displayName($actor),
                    'reply_to' => $addr,
                ];
            }
        }
        // No heading: the subject line already says it.
        $html = self::layout('', $bodyHtml);

        $sent = 0;
        foreach ($people as $uid => $m) {
            // Login and personal email, de-duplicated.
            $addrs = [];
            foreach ([(string) ($m['email'] ?? ''), (string) ($m['personal_email'] ?? '')] as $a) {
                $a = strtolower(trim($a));
                if ($a !== '') {
                    $addrs[$a] = true;
                }
            }
            $i = 0;
            foreach (array_keys($addrs) as $addr) {
                MailQueue::enqueue(
                    $addr,
                    self::displayName($m),
                    $subject,
                    $html,
                    'group_msg:' . $batch . ':' . $uid . ':' . $i,
                    $attachments,
                    $sender
                );
                $sent++;
                $i++;
            }
        }
        if ($sent > 0) {
            AuditLog::record(
                'group_message',
                $actorId,
                'group',
                $groupIds[0] ?? null,
                'groups=' . (count($groupIds) ?: 0) . ' people=' . count($people)
                    . ' recipients=' . $sent . ' files=' . count($attachments)
            );
        }
        return $sent;
    }

    /** A learner has been enrolled (or self-enrolled) in a course. */
    public static function courseEnrolled(int $userId, array $course): void
    {
        if (!self::enabled()) {
            return;
        }
        $user = UserService::getById($userId);
        if ($user === null || ($user['email'] ?? '') === '') {
            return;
        }
        self::courseEmail($userId, $course, 'enroll', 'enroll:' . $userId . ':' . (int) $course['id']);
    }

    /** A learner's request to join an invitation-only course was approved. */
    public static function accessRequestApproved(int $userId, array $course): void
    {
        self::courseEmail($userId, $course, 'access_approved', 'approved:' . $userId . ':' . (int) $course['id']);
    }

    /**
     * A learner's request to join an invitation-only course was declined.
     * $round separates one application from a later one in the dedupe key.
     */
    public static function accessRequestDeclined(int $userId, array $course, string $round): void
    {
        self::courseEmail(
            $userId,
            $course,
            'access_declined',
            'declined:' . $userId . ':' . (int) $course['id'] . ':' . $round
        );
    }

    /**
     * Tell someone who asked that a full course is taking people again. The
     * dedupe key carries the day so a later reopening can notify again.
     *
     * @param array<string, mixed> $course
     */
    public static function enrollmentReopened(int $userId, array $course): void
    {
        self::courseEmail(
            $userId,
            $course,
            'enrollment_open',
            'reopened:' . $userId . ':' . (int) $course['id'] . ':' . date('Y-m-d')
        );
    }

    /**
     * Render a course email for on-screen preview instead of queueing it.
     *
     * @param array<string, mixed> $template a EmailTemplateService::get() result
     * @param array<string, mixed> $user     who the placeholders stand in for
     * @param array<string, mixed> $course
     * @return array{subject: string, html: string}
     */
    public static function previewCourseEmail(array $template, array $user, array $course): array
    {
        $url      = self::link('courses/view.php?c=' . CourseService::publicId($course));
        $rendered = EmailTemplateService::render(
            $template,
            $user,
            $course,
            self::button($url, (string) $template['button_label'])
        );
        return [
            'subject' => $rendered['subject'],
            'html'    => self::layout($rendered['heading'], $rendered['body_html']),
        ];
    }

    /**
     * Send one of a course's editable emails, unless the course switched it off.
     *
     * @param array<string, mixed> $course
     */
    private static function courseEmail(int $userId, array $course, string $kind, string $dedupeKey): void
    {
        if (!self::enabled()) {
            return;
        }
        $user = UserService::getById($userId);
        if ($user === null || ($user['email'] ?? '') === '') {
            return;
        }
        $template = EmailTemplateService::get((int) $course['id'], $kind);
        if (!$template['is_enabled']) {
            return;
        }

        $url = self::link('courses/view.php?c=' . CourseService::publicId($course));
        // While a signup link is live, point there: the catalog may not allow enrolling.
        if ($kind === 'enrollment_open' && SignupLinkService::isActive($course)) {
            $url = self::link(SignupLinkService::path($course));
        }
        $rendered = EmailTemplateService::render(
            $template,
            $user,
            $course,
            self::button($url, (string) $template['button_label'])
        );

        self::enqueueToUser(
            $user,
            $rendered['subject'],
            self::layout($rendered['heading'], $rendered['body_html']),
            $dedupeKey
        );
    }

    /** A learner has completed every lesson in a course. */
    public static function courseCompleted(int $userId, array $course, array $completion): void
    {
        if (!self::enabled()) {
            return;
        }
        $user = UserService::getById($userId);
        if ($user === null || ($user['email'] ?? '') === '') {
            return;
        }
        $name = self::displayName($user);
        $certUrl = self::link('courses/certificate.php?c=' . CourseService::publicId($course));
        $issues = (int) ($course['issues_certificate'] ?? 1) === 1;
        $body = '<p>Congratulations ' . e($name) . '!</p>'
            . '<p>You have completed <strong>' . e((string) $course['title']) . '</strong>.</p>'
            . ($issues
                ? '<p>Your certificate of completion is ready.</p>' . self::button($certUrl, 'Download certificate')
                    . self::badgeLinks($user, $course, $completion)
                : '')
            . '<p>Well done on finishing the course.</p>';
        self::enqueueToUser(
            $user,
            'You completed ' . (string) $course['title'],
            self::layout('Course completed', $body),
            'complete:' . $userId . ':' . (int) $course['id']
        );
    }

    /** Open Badge and LinkedIn links for a certificate email. The badge is bound to the login email. */
    private static function badgeLinks(array $user, array $course, array $completion): string
    {
        $serial = (string) ($completion['serial'] ?? '');
        if ($serial === '' || !CertificateService::hasPublicLink()) {
            return '';
        }
        $badge = CertificateService::badgeImageUrl($serial);
        $link  = CertificateService::badgeUrl($serial);
        return '<p>Your certificate link is <a href="' . e($link) . '">' . e($link) . '</a>. Anyone can open it to '
            . 'confirm your certificate is genuine, and badge sites such as Credly can import your badge from it.</p>'
            . '<p><strong>Share it.</strong> '
            . '<a href="' . e($badge) . '">Download your Open Badge</a> to add to Credly, Badgr, or any Open Badges '
            . 'backpack, or <a href="' . e(CertificateService::linkedInUrl($course, $completion)) . '">add this '
            . 'certificate to your LinkedIn profile</a>.</p>'
            . '<p>The badge belongs to <strong>' . e((string) $user['email'])
            . '</strong>, so add and verify that address on the badge site before you import it.</p>';
    }

    /** Email a learner their certificate as a PDF. False when email is off or there is no address. */
    public static function emailCertificate(int $userId, array $course, array $completion): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $user = UserService::getById($userId);
        if ($user === null || ($user['email'] ?? '') === '') {
            return false;
        }
        $serial = (string) ($completion['serial'] ?? '');
        $pdf    = CertificateService::renderPdf($user, $course, $completion);
        $file   = 'certificate-' . preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) $course['title'])) . '.pdf';
        $attach = MailAttachmentService::storeBytes($pdf, $file, 'application/pdf');

        $name    = self::displayName($user);
        $certUrl = self::link('courses/certificate.php?c=' . CourseService::publicId($course));
        $body = '<p>Congratulations ' . e($name) . '!</p>'
            . '<p>Here is your certificate of completion for <strong>' . e((string) $course['title']) . '</strong>'
            . ($attach !== null ? ', attached to this email as a PDF.' : '.') . '</p>'
            . self::button($certUrl, 'Download certificate')
            . '<p>Certificate number <strong>' . e($serial) . '</strong>.</p>'
            . self::badgeLinks($user, $course, $completion);
        self::enqueueToUser(
            $user,
            'Your certificate: ' . (string) $course['title'],
            self::layout('Your certificate', $body),
            // Keyed to the minute: a double click sends once, a later request sends again.
            'certemail:' . $userId . ':' . (int) $course['id'] . ':' . gmdate('YmdHi'),
            $attach !== null ? [$attach] : []
        );
        return true;
    }

    /** Reminder for an unfinished course. $dedupeKey should vary by day. */
    public static function courseReminder(array $user, array $course, int $percent, string $dedupeKey): void
    {
        $name = self::displayName($user);
        $url = self::link('courses/view.php?c=' . CourseService::publicId($course));
        $body = '<p>Hi ' . e($name) . ',</p>'
            . '<p>You are <strong>' . $percent . '%</strong> of the way through '
            . '<strong>' . e((string) $course['title']) . '</strong>. Pick up where you left off.</p>'
            . self::button($url, 'Resume course');
        self::enqueueToUser(
            $user,
            'Continue your course: ' . (string) $course['title'],
            self::layout('Keep going', $body),
            $dedupeKey
        );
    }

    /** Notify the course's instructors that a submission needs manual grading. */
    public static function assessmentAwaitingGrading(int $submissionId, array $lesson, array $course, array $student): void
    {
        if (!self::enabled()) {
            return;
        }
        $instructors = EnrollmentService::listInstructors((int) $course['id']);
        if ($instructors === []) {
            return;
        }
        $studentName = self::displayName($student);
        $url = self::link('lessons/gradebook.php?c=' . LessonService::publicId($lesson));
        foreach ($instructors as $ins) {
            $u = UserService::getById((int) $ins['user_id']);
            if ($u === null || ($u['email'] ?? '') === '') {
                continue;
            }
            $name = self::displayName($u);
            $body = '<p>Hi ' . e($name) . ',</p>'
                . '<p><strong>' . e($studentName) . '</strong> submitted <strong>' . e((string) $lesson['title'])
                . '</strong> in <strong>' . e((string) $course['title']) . '</strong>, and it is waiting to be graded.</p>'
                . self::button($url, 'Open the gradebook');
            self::enqueueToUser(
                $u,
                'Submission to grade: ' . (string) $lesson['title'],
                self::layout('A submission needs grading', $body),
                'gradereq:' . $submissionId . ':' . (int) $ins['user_id']
            );
        }
    }

    /** An instructor finished grading a learner's submission. Notifies the learner. */
    public static function assessmentGraded(int $submissionId, int $userId, array $lesson, array $course, array $submission): void
    {
        if (!self::enabled()) {
            return;
        }
        $user = UserService::getById($userId);
        if ($user === null || ($user['email'] ?? '') === '') {
            return;
        }
        $name = self::displayName($user);
        $url  = self::link('lessons/view.php?c=' . LessonService::publicId($lesson));
        $scoreLine = '';
        if (($submission['score'] ?? null) !== null && ($submission['max_score'] ?? null) !== null) {
            $scoreLine = '<p>Your score: <strong>' . e((string) (float) $submission['score'])
                . ' / ' . e((string) (float) $submission['max_score']) . '</strong></p>';
        }
        $body = '<p>Hi ' . e($name) . ',</p>'
            . '<p>Your submission for <strong>' . e((string) $lesson['title']) . '</strong> in <strong>'
            . e((string) $course['title']) . '</strong> has been graded.</p>'
            . $scoreLine
            . self::button($url, 'View your result');
        self::enqueueToUser(
            $user,
            'Your submission was graded: ' . (string) $lesson['title'],
            self::layout('Your submission was graded', $body),
            'graded:' . $submissionId
        );
    }

    /** Notify the course's instructors that a learner finished an auto-graded quiz or exam. */
    public static function assessmentCompleted(int $submissionId, array $lesson, array $course, array $student, array $submission): void
    {
        if (!self::enabled()) {
            return;
        }
        $instructors = EnrollmentService::listInstructors((int) $course['id']);
        if ($instructors === []) {
            return;
        }
        $studentName = self::displayName($student);
        $scoreLine = '';
        if (($submission['score'] ?? null) !== null && ($submission['max_score'] ?? null) !== null) {
            $scoreLine = '<p>Score: <strong>' . e((string) (float) $submission['score'])
                . ' / ' . e((string) (float) $submission['max_score']) . '</strong></p>';
        }
        $url = self::link('lessons/gradebook.php?c=' . LessonService::publicId($lesson));
        foreach ($instructors as $ins) {
            $u = UserService::getById((int) $ins['user_id']);
            if ($u === null || ($u['email'] ?? '') === '') {
                continue;
            }
            $name = self::displayName($u);
            $body = '<p>Hi ' . e($name) . ',</p>'
                . '<p><strong>' . e($studentName) . '</strong> completed <strong>' . e((string) $lesson['title'])
                . '</strong> in <strong>' . e((string) $course['title']) . '</strong>.</p>'
                . $scoreLine
                . self::button($url, 'Open the gradebook');
            self::enqueueToUser(
                $u,
                'Assessment completed: ' . (string) $lesson['title'],
                self::layout('An assessment was completed', $body),
                'completed:' . $submissionId . ':' . (int) $ins['user_id']
            );
        }
    }

    private static function displayName(array $user): string
    {
        $name = trim((string) ($user['full_name'] ?? ''));
        return $name !== '' ? $name : (string) ($user['username'] ?? 'there');
    }
}
