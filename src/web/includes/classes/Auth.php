<?php
/**
 * Authentication: local login, lockout, rate-limited TOTP, session handling.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Auth
{
    private static ?array $currentUser = null;
    private static bool $resolved = false;

    // ---------------------------------------------------------- current user
    public static function currentUser(): ?array
    {
        if (self::$resolved) {
            return self::$currentUser;
        }
        self::$resolved = true;

        $userId = $_SESSION['user_id'] ?? null;
        // A remembered device may sign itself back in, but never mid-way
        // through a password-then-code sign-in.
        if ($userId === null && !isset($_SESSION['pending_totp_user_id']) && session_status() === PHP_SESSION_ACTIVE
            && !defined('LMS_PASSIVE_REQUEST')) {
            $userId = RememberDevice::restore();
        }
        if ($userId === null) {
            return self::$currentUser = null;
        }

        $user = Database::run(
            'SELECT id, username, email, personal_email, full_name, first_name, last_name, is_active, email_verified, must_change_password,
                    totp_enabled, preferred_language, auth_source, sso_link, sessions_valid_after
             FROM users WHERE id = ? AND is_active = 1',
            [(int) $userId]
        )->fetch();

        // Revocation: a login older than the account's "sessions valid after"
        // cutoff is stale even with an intact cookie.
        if ($user && $user['sessions_valid_after'] !== null) {
            $authAt = (int) ($_SESSION['auth_at'] ?? 0);
            $cutoff = Database::epoch((string) $user['sessions_valid_after']) ?? 0;
            if ($authAt < $cutoff) {
                Session::destroy();
                return self::$currentUser = null;
            }
        }

        // A "view as" session runs on the actor's authority, so re-check it
        // on every request.
        if ($user && Impersonation::isActive() && !Impersonation::actorStillValid((int) $user['id'])) {
            Session::destroy();
            return self::$currentUser = null;
        }
        if ($user) {
            // A non-administrator's view-as may look but not act.
            Impersonation::enforceReadOnly();
        }

        self::$currentUser = ($user ?: null);
        if (self::$currentUser !== null && !defined('LMS_PASSIVE_REQUEST')) {
            // Record activity once per request; a background poll does not count.
            self::touchActivity();
        }
        return self::$currentUser;
    }

    public static function isLoggedIn(): bool
    {
        return self::currentUser() !== null;
    }

    // ------------------------------------------------------------ local login
    /**
     * @return array{status: string, message?: string}
     *   status is one of: ok, requires_totp, invalid, locked, inactive, unverified.
     */
    public static function login(string $username, string $password): array
    {
        // Per-IP throttle first, before any database lookup or hash check.
        $ipKey    = 'login:' . Security::clientIp();
        $ipMax    = max(3, (int) Settings::get('login_ip_max', '20'));
        $ipWindow = max(60, ((int) Settings::get('login_ip_minutes', '15')) * 60);
        if (RateLimiter::isLocked($ipKey)) {
            return ['status' => 'invalid', 'message' => 'Too many sign-in attempts. Please try again later.'];
        }

        // Username or email address.
        $identifier = trim($username);
        $user = Database::run(
            'SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1',
            [$identifier, strtolower($identifier)]
        )->fetch();

        // In SAML-only mode only the break-glass admin may use local login.
        // Checked against the resolved account, so username or email works.
        $canonical = $user['username'] ?? $identifier;
        if (!self::localLoginAllowedFor($canonical)) {
            AuditLog::record('login_blocked_saml_only', null, 'user', null, 'identifier=' . $identifier);
            return ['status' => 'saml_only', 'message' => 'Local sign-in is disabled. Use single sign-on.'];
        }

        // Clear an expired lock so a fresh counting window starts.
        if ($user && $user['account_locked_until'] !== null
            && (Database::epoch((string) $user['account_locked_until']) ?? 0) <= time()) {
            self::resetFailedLogin((int) $user['id']);
            $user['account_locked_until'] = null;
            $user['failed_login_attempts'] = 0;
        }
        // Evaluate the lock BEFORE verifying the password.
        $locked = $user && $user['account_locked_until'] !== null;

        // Wrong guesses lock the (account, source address) pair, so a guesser
        // cannot lock the owner out from elsewhere. The account-wide lock is a
        // much higher ceiling against guessing from many addresses.
        $pairKey    = $user ? 'loginpair:' . (int) $user['id'] . ':' . Security::clientIp() : null;
        $pairMax    = max(3, (int) Config::get('auth.max_login_attempts', 5));
        $pairWindow = max(60, (int) Config::get('auth.lockout_duration', 1800));
        if ($pairKey !== null && RateLimiter::isLocked($pairKey)) {
            $locked = true;
        }

        // A locked account is not tested at all: every failure gets the same
        // message, so the lock gives no hint about the password.
        $passwordOk = !$locked && $user && $user['password_hash'] !== null
            && Encryption::verifyPassword($password, (string) $user['password_hash']);
        if ($locked || !$user || $user['password_hash'] === null) {
            // Spend the same work as a real check (no timing oracle).
            Encryption::hashPassword($password);
        }

        if (!$passwordOk) {
            // Count the per-account failure only when not already locked, so a
            // stream of wrong passwords cannot renew the lock forever. The
            // per-IP failure always counts.
            if ($user && !$locked) {
                self::handleFailedLogin($user);
                RateLimiter::recordFailure((string) $pairKey, $pairMax, $pairWindow);
            }
            RateLimiter::recordFailure($ipKey, $ipMax, $ipWindow);
            AuditLog::record($locked ? 'login_refused_locked' : 'login_failed', null, 'user', $user['id'] ?? null, 'username=' . $username);
            return ['status' => 'invalid', 'message' => 'Invalid username or password. After several failed attempts an account is locked for a while.'];
        }


        self::resetFailedLogin((int) $user['id']);

        if (!(int) $user['is_active']) {
            return ['status' => 'inactive', 'message' => 'This account is not active.'];
        }
        if (!(int) $user['email_verified']) {
            return ['status' => 'unverified', 'message' => 'Please verify your email address before signing in.'];
        }
        // Only an allowed sign-in clears this address's failure count.
        RateLimiter::clear($ipKey);
        RateLimiter::clear((string) $pairKey);

        if (Encryption::needsRehash((string) $user['password_hash'])) {
            Database::run('UPDATE users SET password_hash = ? WHERE id = ?',
                [Encryption::hashPassword($password), (int) $user['id']]);
        }

        if ((int) $user['totp_enabled']) {
            $_SESSION['pending_totp_user_id'] = (int) $user['id'];
            return ['status' => 'requires_totp'];
        }

        self::establishSession($user);
        return ['status' => 'ok'];
    }

    // ------------------------------------------------------------ totp step
    /**
     * Verify the TOTP code for the pending login. Rate limited per user.
     *
     * @return array{status: string, message?: string}
     */
    public static function verifyTotp(string $code): array
    {
        $userId = $_SESSION['pending_totp_user_id'] ?? null;
        if ($userId === null) {
            return ['status' => 'invalid', 'message' => 'No pending sign-in.'];
        }

        $key   = 'totp:' . $userId;
        // IP-scoped limiter: stops one host guessing codes across many accounts.
        $ipKey = 'totpip:' . Security::clientIp();
        $max    = (int) Config::get('auth.totp.max_attempts', 5);
        $window = (int) Config::get('auth.totp.lockout_window', 900);
        if (RateLimiter::isLocked($key) || RateLimiter::isLocked($ipKey)) {
            return ['status' => 'locked', 'message' => 'Too many attempts. Try again later.'];
        }

        $user = Database::run('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int) $userId])->fetch();
        if (!$user || $user['totp_secret_encrypted'] === null) {
            RateLimiter::recordFailure($ipKey, $max * 3, $window);
            return ['status' => 'invalid', 'message' => 'Invalid code.'];
        }

        $secret  = Encryption::decrypt((string) $user['totp_secret_encrypted']);
        $counter = $secret !== null ? Totp::matchedCounter($secret, $code) : null;
        if ($counter !== null) {
            // Reject replay of a counter at or before the last accepted one.
            $lastCounter = $user['totp_last_counter'] !== null ? (int) $user['totp_last_counter'] : 0;
            if ($counter <= $lastCounter) {
                RateLimiter::recordFailure($key, $max, $window);
                AuditLog::record('totp_replay', (int) $userId, 'user', (int) $userId);
                return ['status' => 'invalid', 'message' => 'Invalid code.'];
            }
            // Claim the counter in one conditional UPDATE; only the request
            // that changes the row may sign in.
            $claimed = Database::run(
                'UPDATE users SET totp_last_counter = ?
                  WHERE id = ? AND is_active = 1 AND totp_secret_encrypted IS NOT NULL
                    AND (totp_last_counter IS NULL OR totp_last_counter < ?)',
                [$counter, (int) $user['id'], $counter]
            )->rowCount();
            if ($claimed !== 1) {
                RateLimiter::recordFailure($key, $max, $window);
                AuditLog::record('totp_replay', (int) $userId, 'user', (int) $userId);
                return ['status' => 'invalid', 'message' => 'Invalid code.'];
            }
            RateLimiter::clear($key);
            unset($_SESSION['pending_totp_user_id']);
            self::establishSession($user);
            return ['status' => 'ok'];
        }

        RateLimiter::recordFailure($key, $max, $window);
        // The IP limiter allows more, since accounts may share an address.
        RateLimiter::recordFailure($ipKey, $max * 3, $window);
        AuditLog::record('totp_failed', (int) $userId, 'user', (int) $userId);
        return ['status' => 'invalid', 'message' => 'Invalid code.'];
    }

    /**
     * Revoke all sessions for a user by moving their "sessions valid after"
     * cutoff to now. Call on any credential change. With $keepCurrent, the
     * acting user's own session survives.
     */
    public static function revokeSessions(int $userId, bool $keepCurrent = false): void
    {
        Database::run('UPDATE users SET sessions_valid_after = NOW() WHERE id = ?', [$userId]);
        // Outstanding reset links end with the old credential.
        self::voidResetTokens($userId);
        // Personal tokens are long-lived sign-ins too.
        UserTokenService::revokeAll($userId);
        // Remembered devices too, except the one making a self-service change.
        RememberDevice::forgetAll($userId, $keepCurrent && (int) ($_SESSION['user_id'] ?? 0) === $userId);
        // Best effort; the cutoff above is the real control.
        Database::run('DELETE FROM sessions WHERE user_id = ?', [$userId]);

        if ($keepCurrent && (int) ($_SESSION['user_id'] ?? 0) === $userId) {
            $row = Database::run('SELECT sessions_valid_after FROM users WHERE id = ?', [$userId])->fetch();
            // Stamp the current session at the cutoff so it survives.
            $_SESSION['auth_at'] = $row && $row['sessions_valid_after'] !== null
                ? (Database::epoch((string) $row['sessions_valid_after']) ?? time())
                : time();
            Session::regenerate();
        }
    }

    /** Mark every unused password-reset link for an account as spent. */
    public static function voidResetTokens(int $userId): void
    {
        Database::run(
            'UPDATE user_tokens SET used_at = NOW()
              WHERE user_id = ? AND type = "password_reset" AND used_at IS NULL',
            [$userId]
        );
    }

    // ------------------------------------------------------- session helpers
    /**
     * @param bool $restored true when a remembered device is signing itself back
     *                       in: no password was typed, so it is audited as such and
     *                       raises no new-device alert (the device is not new).
     */
    public static function establishSession(array $user, bool $restored = false): void
    {
        Session::regenerate();
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['auth_at'] = time();
        Security::rotateCsrfToken();

        // "Keep me signed in", carried past the code step.
        if (!$restored && !empty($_SESSION['remember_requested'])) {
            RememberDevice::issue((int) $user['id']);
        }
        unset($_SESSION['remember_requested']);

        $ip = Security::clientIp();
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        // Flag a sign-in from an unfamiliar IP (not a first login). Must run
        // before the new login_sessions row is written below.
        $isNewDevice = false;
        if (!$restored && Settings::get('new_device_alert', '1') === '1') {
            $prior = (int) Database::run('SELECT COUNT(*) FROM login_sessions WHERE user_id = ?', [(int) $user['id']])->fetchColumn();
            if ($prior > 0) {
                $sameIp = (int) Database::run(
                    'SELECT COUNT(*) FROM login_sessions WHERE user_id = ? AND ip_address = ?',
                    [(int) $user['id'], $ip]
                )->fetchColumn();
                $isNewDevice = $sameIp === 0;
            }
        }

        Database::run('UPDATE users SET last_login_at = NOW() WHERE id = ?', [(int) $user['id']]);
        Database::run(
            'INSERT INTO sessions (id, user_id, ip_address, user_agent)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), last_activity = NOW()',
            [session_id(), (int) $user['id'], $ip, $ua]
        );

        // Login history for engagement reporting (kept after logout).
        Database::run(
            'INSERT INTO login_sessions (user_id, session_id, ip_address, user_agent) VALUES (?, ?, ?, ?)',
            [(int) $user['id'], session_id(), $ip, $ua]
        );
        $_SESSION['login_session_id'] = (int) Database::pdo()->lastInsertId();

        AuditLog::record($restored ? 'login_remembered' : 'login_success', (int) $user['id'], 'user', (int) $user['id']);

        if ($isNewDevice) {
            NotificationService::newDeviceLogin($user, $ip, $ua);
        }
    }

    /** Extend the current login history row's last-seen time (once per request). */
    public static function touchActivity(): void
    {
        $lsId = $_SESSION['login_session_id'] ?? null;
        if ($lsId !== null) {
            Database::run('UPDATE login_sessions SET last_seen_at = NOW() WHERE id = ? AND ended_at IS NULL', [(int) $lsId]);
        }
    }

    /**
     * Seconds of real activity recorded against the current login session,
     * accumulated by heartbeat.php.
     */
    public static function activeSeconds(): int
    {
        $lsId = (int) ($_SESSION['login_session_id'] ?? 0);
        $user = self::currentUser();
        if ($lsId <= 0 || !$user) {
            return 0;
        }
        try {
            return (int) Database::run(
                'SELECT active_seconds FROM login_sessions WHERE id = ? AND user_id = ?',
                [$lsId, (int) $user['id']]
            )->fetchColumn();
        } catch (\Throwable $e) {
            return 0;   // a clock starting at zero beats a page that will not load
        }
    }

    public static function logout(): void
    {
        $user = self::currentUser();
        if ($user) {
            AuditLog::record('logout', (int) $user['id'], 'user', (int) $user['id']);
        }
        // Close the login history row.
        $lsId = $_SESSION['login_session_id'] ?? null;
        if ($lsId !== null) {
            Database::run('UPDATE login_sessions SET ended_at = NOW(), last_seen_at = NOW() WHERE id = ? AND ended_at IS NULL', [(int) $lsId]);
        }
        Database::run('DELETE FROM sessions WHERE id = ?', [session_id()]);
        // This device stops remembering the person.
        RememberDevice::forgetThisDevice();
        Session::destroy();
        self::$currentUser = null;
        self::$resolved = true;
    }

    // --------------------------------------------------------- login attempts
    private static function handleFailedLogin(array $user): void
    {
        // Account-wide ceiling: ten times the per-address limit unless set.
        $max      = (int) Config::get('auth.account_lock_attempts',
            10 * max(3, (int) Config::get('auth.max_login_attempts', 5)));
        $lockout  = (int) Config::get('auth.lockout_duration', 1800);

        // Incremented in one statement so parallel wrong guesses all count.
        Database::run(
            'UPDATE users SET failed_login_attempts = failed_login_attempts + 1,
                    account_locked_until = IF(failed_login_attempts >= ?,
                                              DATE_ADD(NOW(), INTERVAL ? SECOND), account_locked_until)
              WHERE id = ?',
            [$max, $lockout, (int) $user['id']]
        );
        if ((int) $user['failed_login_attempts'] + 1 >= $max) {
            AuditLog::record('account_locked', (int) $user['id'], 'user', (int) $user['id']);
        }
    }

    private static function resetFailedLogin(int $userId): void
    {
        Database::run(
            'UPDATE users SET failed_login_attempts = 0, account_locked_until = NULL WHERE id = ?',
            [$userId]
        );
    }

    // ----------------------------------------------------------- local toggle
    public static function localLoginEnabled(): bool
    {
        try {
            $override = Config::get('auth.local_login_enabled', null);
            if ($override !== null) {
                return (bool) $override;
            }
            $row = Database::run(
                "SELECT config_value FROM app_config WHERE config_key = 'local_login_enabled'"
            )->fetch();
            return $row ? (bool) (int) $row['config_value'] : true;
        } catch (\Throwable $e) {
            // Anti-lockout: on any config-read failure, keep local login available.
            return true;
        }
    }

    /**
     * The username that may always use local login, even in SAML-only mode.
     * Config (auth.break_glass_admin) overrides the database; default "admin".
     */
    public static function breakGlassAdmin(): string
    {
        try {
            $override = Config::get('auth.break_glass_admin', null);
            if (is_string($override) && trim($override) !== '') {
                return trim($override);
            }
            $row = Database::run(
                "SELECT config_value FROM app_config WHERE config_key = 'break_glass_admin_username'"
            )->fetch();
            if ($row && trim((string) $row['config_value']) !== '') {
                return trim((string) $row['config_value']);
            }
        } catch (\Throwable $e) {
            // fall through to default
        }
        return 'admin';
    }

    /**
     * Whether local login is permitted for this username: enabled for
     * everyone, or the username is the break-glass admin.
     */
    public static function localLoginAllowedFor(string $username): bool
    {
        if (self::localLoginEnabled()) {
            return true;
        }
        return strcasecmp(trim($username), self::breakGlassAdmin()) === 0;
    }

    // -------------------------------------------------------- password policy
    /**
     * @return array{0: bool, 1: string[]}
     */
    public static function passwordMeetsPolicy(string $password): array
    {
        $errors = [];

        // Length is the only composition rule (NIST 800-63B); floored for safety.
        $default = (int) (((array) Config::get('auth.password', []))['min_length'] ?? 12);
        $min = max(8, (int) Settings::get('password_min_length', (string) $default));
        if (strlen($password) < $min) {
            $errors[] = "Password must be at least {$min} characters.";
        }
        // Reject common and known-breached passwords, once the length passes.
        if ($errors === []) {
            $reason = PasswordScreen::rejectionReason($password);
            if ($reason !== '') {
                $errors[] = $reason;
            }
        }
        return [$errors === [], $errors];
    }

    // ----------------------------------------------------------- totp enroll
    /**
    /**
     * Begin enrollment: returns a fresh secret and its provisioning URI. The
     * secret is not saved until confirmTotp() verifies a code.
     *
     * @return array{secret: string, uri: string}
     */
    public static function beginTotpEnrollment(array $user): array
    {
        $secret = Totp::generateSecret();
        return [
            'secret' => $secret,
            'uri'    => Totp::provisioningUri($secret, (string) $user['username']),
        ];
    }

    public static function confirmTotp(int $userId, string $secret, string $code): bool
    {
        if (!Totp::verify($secret, $code)) {
            return false;
        }
        // Only when no second factor is active; replacing an active one means
        // turning it off first, which needs its code.
        $done = Database::run(
            'UPDATE users SET totp_enabled = 1, totp_secret_encrypted = ? WHERE id = ? AND totp_enabled = 0',
            [Encryption::encrypt($secret), $userId]
        )->rowCount() > 0;
        if (!$done) {
            return false;
        }
        AuditLog::record('totp_enabled', $userId, 'user', $userId);
        return true;
    }

    public static function disableTotp(int $userId): void
    {
        Database::run(
            'UPDATE users SET totp_enabled = 0, totp_secret_encrypted = NULL WHERE id = ?',
            [$userId]
        );
        AuditLog::record('totp_disabled', $userId, 'user', $userId);
    }
}
