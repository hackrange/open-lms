<?php
/**
 * Self-signup and email verification. New accounts cannot sign in until the
 * email address is verified.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Registration
{
    /**
     * @return array{status: string, message: string}
     *   status is one of: ok, error.
     */
    public static function register(
        string $username,
        string $email,
        string $password,
        string $firstName = '',
        string $lastName = ''
    ): array {
        $username  = strtolower(trim($username));
        $email     = strtolower(trim($email));
        $firstName = trim($firstName);
        $lastName  = trim($lastName);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Enter a valid email address.'];
        }
        if ($firstName === '' || $lastName === '') {
            return ['status' => 'error', 'message' => 'Enter your first and last name.'];
        }
        // At signup the username is the email address; otherwise the usual rules apply.
        if ($username !== $email && !preg_match('/^[a-zA-Z0-9_.\-]{3,150}$/', $username)) {
            return ['status' => 'error', 'message' => 'Choose a username of 3 to 150 letters, numbers, dot, dash, or underscore.'];
        }
        [$ok, $errors] = Auth::passwordMeetsPolicy($password);
        if (!$ok) {
            return ['status' => 'error', 'message' => implode(' ', $errors)];
        }

        // Username conflicts are reported; email conflicts are not (anti-enumeration).
        $usernameTaken = Database::run('SELECT 1 FROM users WHERE username = ?', [$username])->fetchColumn();
        if ($usernameTaken) {
            // Email used as the username: answer like any other existing address.
            if ($username === $email) {
                return ['status' => 'exists', 'message' => 'An account with that email already exists. Please sign in.'];
            }
            return ['status' => 'error', 'message' => 'That username is not available.'];
        }

        // Self-signup may not reuse an address held as a login or personal email.
        $emailExists = Database::run(
            'SELECT id FROM users WHERE email = ? OR personal_email = ?',
            [$email, $email]
        )->fetchColumn();
        if ($emailExists) {
            return ['status' => 'exists', 'message' => 'An account with that email already exists. Please sign in.'];
        }

        $defaultRole = (string) Config::get('auth.signup.default_role', 'student');

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::run(
                'INSERT INTO users (username, email, first_name, last_name, full_name, password_hash, auth_source, is_active, email_verified)
                 VALUES (?, ?, ?, ?, ?, ?, "local", 1, 0)',
                [$username, $email, $firstName, $lastName, trim($firstName . ' ' . $lastName), Encryption::hashPassword($password)]
            );
            $userId = (int) $pdo->lastInsertId();

            $group = Database::run('SELECT id FROM acl_groups WHERE name = ?', [$defaultRole])->fetchColumn();
            if ($group) {
                Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)',
                    [$userId, (int) $group]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('Registration failed: ' . $e->getMessage());
            return ['status' => 'error', 'message' => 'Could not complete signup. Please try again.'];
        }

        self::sendEmailOtp($userId, $email, $firstName);
        AuditLog::record('signup', $userId, 'user', $userId);
        // No-op unless enabled in the email settings.
        NotificationService::adminNewSignup($userId);

        return [
            'status'  => 'ok',
            'message' => 'We sent a verification code to your email. Enter it to activate your account.',
            'user_id' => $userId,
        ];
    }

    /**
     * Run a posted signup form: bot challenge, enumeration throttle, then
     * register(). The caller checks CSRF.
     *
     * @param array<string, mixed> $post
     * @return array{status: string, message: string, user_id?: int}
     *   status is one of: ok, exists, error.
     */
    public static function submitForm(array $post): array
    {
        $ip = Security::clientIp();
        if (!Turnstile::verify((string) ($post['cf-turnstile-response'] ?? ''), $ip)) {
            return ['status' => 'error', 'message' => 'Please complete the verification challenge and try again.'];
        }

        // Enumeration throttle: block an IP that probes too many distinct emails in an hour.
        $email = (string) ($post['email'] ?? '');
        if (SignupThrottle::enabled()) {
            $enumMax  = max(1, (int) Settings::get('signup_enum_max_emails', '6'));
            $enumBase = max(30, (int) Settings::get('signup_enum_block_seconds', '300'));
            if (SignupThrottle::isBlocked($ip)
                || SignupThrottle::shouldBlock($ip, $email, $enumMax, $enumBase)) {
                return ['status' => 'error', 'message' => 'Too many signup attempts from your network. Please try again in a few minutes.'];
            }
        }

        // The email address doubles as the username.
        return self::register(
            $email,
            $email,
            (string) ($post['password'] ?? ''),
            (string) ($post['first_name'] ?? ''),
            (string) ($post['last_name'] ?? '')
        );
    }

    /** Length of the emailed one-time verification code. */
    private const OTP_LENGTH = 10;

    private static function otpLifetime(): int
    {
        return (int) Config::get('auth.signup.otp_lifetime', 900); // 15 minutes
    }

    /** Generate a numeric one-time code, store only its hash, and email it. Earlier codes stop working. */
    public static function sendEmailOtp(int $userId, string $email, string $name): void
    {
        Database::run(
            'UPDATE user_tokens SET used_at = NOW()
             WHERE user_id = ? AND type = "email_otp" AND used_at IS NULL',
            [$userId]
        );

        $code = self::generateCode();
        Database::run(
            'INSERT INTO user_tokens (user_id, token_hash, type, expires_at)
             VALUES (?, ?, "email_otp", DATE_ADD(NOW(), INTERVAL ? SECOND))',
            [$userId, hash('sha256', $code), self::otpLifetime()]
        );

        $app     = Theme::appName();
        $minutes = (int) round(self::otpLifetime() / 60);
        $body = '<p>Welcome to ' . htmlspecialchars($app, ENT_QUOTES) . '.</p>'
              . '<p>Your verification code is:</p>'
              . '<p style="font-size:24px;font-weight:bold;letter-spacing:3px;">' . htmlspecialchars($code, ENT_QUOTES) . '</p>'
              . '<p>Enter this code to activate your account. It expires in ' . $minutes . ' minutes.</p>'
              . '<p>If you did not request this, you can ignore this message.</p>';

        Mailer::send($email, $name, 'Your ' . $app . ' verification code', $body);
    }

    private static function generateCode(): string
    {
        $max = (10 ** self::OTP_LENGTH) - 1;
        return str_pad((string) random_int(0, $max), self::OTP_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Verify an emailed code. Every failure returns the same generic error;
     * the caller rate limits attempts.
     *
     * @return array{status: string, message: string, signup?: array|null}
     */
    public static function verifyEmailOtp(string $email, string $code): array
    {
        $email = strtolower(trim($email));
        $code  = preg_replace('/\D/', '', $code) ?? '';
        $generic = ['status' => 'error', 'message' => 'That code is invalid or has expired.'];

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($code) !== self::OTP_LENGTH) {
            return $generic;
        }

        $user = Database::run(
            'SELECT id, email_verified FROM users WHERE email = ? LIMIT 1',
            [$email]
        )->fetch();
        if (!$user || (int) $user['email_verified'] === 1) {
            return $generic;
        }

        $row = Database::run(
            'SELECT id FROM user_tokens
             WHERE user_id = ? AND type = "email_otp" AND token_hash = ?
               AND used_at IS NULL AND expires_at > NOW()
             LIMIT 1',
            [(int) $user['id'], hash('sha256', $code)]
        )->fetch();
        if (!$row) {
            return $generic;
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::run('UPDATE user_tokens SET used_at = NOW() WHERE id = ?', [(int) $row['id']]);
            Database::run('UPDATE users SET email_verified = 1 WHERE id = ?', [(int) $user['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return ['status' => 'error', 'message' => 'Could not verify your account. Please try again.'];
        }

        AuditLog::record('email_verified', (int) $user['id'], 'user', (int) $user['id']);
        // An account made from a course signup link enrolls now.
        return [
            'status'  => 'ok',
            'message' => 'Your email is verified. You can now sign in.',
            'signup'  => SignupLinkService::fulfillSignup((int) $user['id']),
        ];
    }

    /** Resend a code for an unverified account. Silent for unknown or verified emails; caller rate limits. */
    public static function resendEmailOtp(string $email): void
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $user = Database::run(
            'SELECT id, username FROM users WHERE email = ? AND email_verified = 0 LIMIT 1',
            [$email]
        )->fetch();
        if ($user) {
            self::sendEmailOtp((int) $user['id'], $email, (string) $user['username']);
        }
    }

    public static function sendVerification(int $userId, string $email, string $name): void
    {
        // Compatibility alias for sendEmailOtp().
        self::sendEmailOtp($userId, $email, $name);
    }

    /**
     * @return array{status: string, message: string}
     */
    public static function verifyEmail(string $rawToken): array
    {
        $row = Database::run(
            'SELECT id, user_id FROM user_tokens
             WHERE token_hash = ? AND type = "email_verify" AND used_at IS NULL AND expires_at > NOW()
             LIMIT 1',
            [hash('sha256', $rawToken)]
        )->fetch();

        if (!$row) {
            return ['status' => 'error', 'message' => 'This verification link is invalid or has expired.'];
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::run('UPDATE user_tokens SET used_at = NOW() WHERE id = ?', [(int) $row['id']]);
            Database::run('UPDATE users SET email_verified = 1 WHERE id = ?', [(int) $row['user_id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return ['status' => 'error', 'message' => 'Could not verify your email. Please try again.'];
        }

        AuditLog::record('email_verified', (int) $row['user_id'], 'user', (int) $row['user_id']);
        return ['status' => 'ok', 'message' => 'Your email is verified. You can now sign in.'];
    }
}
