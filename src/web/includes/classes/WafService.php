<?php
/**
 * Lockdown: management layer for the ModSecurity web application firewall.
 *
 * Writes the rule files to the persistent volume and drops a reload request;
 * a root watcher validates the config and reloads Apache.
 *
 * Rule id ranges: 11000-11999 seeded defaults, 12000-12999 IP rules,
 * 20000+ learned/manual whitelist rules.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class WafService
{
    public const MODES = [
        'Off'           => 'Off (disabled)',
        'DetectionOnly' => 'Detection only (log, do not block)',
        'On'            => 'On (enforce and block)',
    ];

    private const LMS_DIR      = '/persistent/modsecurity/lms';
    private const RELOAD_REQ   = '/persistent/modsecurity/requests/reload.request';
    private const RELOAD_STATUS = '/persistent/modsecurity/requests/reload.status';
    private const AUDIT_LOG    = '/persistent/modsecurity/audit_log/modsec_audit.json';
    private const LEARN_LOG    = '/persistent/logs/waf-learn.jsonl';

    // Positive security model (allowlist); independent of the CRS engine mode.
    public const POSITIVE_MODES = [
        'Off'           => 'Off (allowlist not applied)',
        'DetectionOnly' => 'Detection only (log would-be blocks)',
        'On'            => 'On (block anything not allowlisted)',
    ];

    private const ALLOWED_METHODS = ['GET', 'HEAD', 'POST', 'OPTIONS'];

    /** Parameters allowed on any endpoint: the CSRF and Turnstile tokens. */
    private const ALWAYS_ALLOWED_PARAMS = ['csrf_token', 'cf-turnstile-response'];

    // ------------------------------------------------------------- engine mode
    /** The engine mode: On by default, DetectionOnly if the stored value is invalid. */
    public static function engineMode(): string
    {
        $m = (string) Settings::get('waf_engine_mode', 'On');
        return isset(self::MODES[$m]) ? $m : 'DetectionOnly';
    }

    public static function setEngineMode(string $mode): void
    {
        if (!isset(self::MODES[$mode])) {
            $mode = 'DetectionOnly';
        }
        Settings::set('waf_engine_mode', $mode);
    }

    // -------------------------------------------------- positive model (allowlist)
    /** Allowlist enforcement mode; Off by default. */
    public static function positiveMode(): string
    {
        $m = (string) Settings::get('waf_positive_mode', 'Off');
        return isset(self::POSITIVE_MODES[$m]) ? $m : 'Off';
    }

    public static function setPositiveMode(string $mode): void
    {
        Settings::set('waf_positive_mode', isset(self::POSITIVE_MODES[$mode]) ? $mode : 'Off');
    }

    // ------------------------------------------------------- learning capture
    public static function learnEnabled(): bool
    {
        return (string) Settings::get('waf_learn', '0') === '1';
    }

    public static function setLearn(bool $on): void
    {
        Settings::set('waf_learn', $on ? '1' : '0');
    }

    /** Log one request's method, path and top-level parameter names for learning. */
    public static function observeRequest(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($path === '') {
            $path = '/';
        }
        $names = array_values(array_unique(array_merge(
            array_keys($_GET), array_keys($_POST), array_keys($_FILES)
        )));
        $rec = json_encode([
            'm' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'p' => $path,
            'a' => $names,
        ], JSON_UNESCAPED_SLASHES);
        @file_put_contents(self::LEARN_LOG, $rec . "\n", FILE_APPEND | LOCK_EX);
    }

    /** In bytes. */
    public static function learnLogSize(): int
    {
        return is_file(self::LEARN_LOG) ? (int) @filesize(self::LEARN_LOG) : 0;
    }

    public static function clearLearnLog(): void
    {
        @file_put_contents(self::LEARN_LOG, '');
    }

    /**
     * Baseline of legitimate routes. Add every new top-level page here.
     * Sensitive dirs (config, includes, cron, ...) are absent on purpose.
     *
     * @return array<int, array{path:string, match_type:string, methods:string}>
     */
    public static function baselinePaths(): array
    {
        return [
            ['path' => '^/(index\\.php)?$',           'match_type' => 'regex',  'methods' => 'GET,HEAD,POST'],
            ['path' => '/assets/',                    'match_type' => 'prefix', 'methods' => 'GET,HEAD'],
            ['path' => '/auth/',                       'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/courses/',                    'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/lessons/',                    'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/admin/',                      'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/api/',                        'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/saml/',                       'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST'],
            ['path' => '/scim/',                       'match_type' => 'prefix', 'methods' => 'GET,HEAD,POST,PUT,PATCH,DELETE'],
            ['path' => '^/lab/[a-f0-9]{32}',          'match_type' => 'regex',  'methods' => 'GET,HEAD,POST,OPTIONS'],
            // Proxmox exam console, proxied by the vhost.
            ['path' => '^/pve-vnc/[a-f0-9]{32}',      'match_type' => 'regex',  'methods' => 'GET,HEAD,OPTIONS'],
            ['path' => '/media.php',                   'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            // Resumable uploads.
            ['path' => '/media-upload.php',            'match_type' => 'exact',  'methods' => 'POST'],
            // Casting to a TV. The TV fetches media-cast.php itself, with a
            // CORS preflight.
            ['path' => '/media-cast-link.php',         'match_type' => 'exact',  'methods' => 'POST'],
            ['path' => '/media-cast.php',              'match_type' => 'exact',  'methods' => 'GET,HEAD,OPTIONS'],
            ['path' => '/profile.php',                 'match_type' => 'exact',  'methods' => 'GET,HEAD,POST'],
            ['path' => '/branding.php',                'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/meetings.php',                'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/chat-open.php',               'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/environment.php',             'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/impersonate.php',             'match_type' => 'exact',  'methods' => 'GET,HEAD,POST'],
            ['path' => '/dismiss-totp-nag.php',        'match_type' => 'exact',  'methods' => 'POST'],
            ['path' => '/heartbeat.php',               'match_type' => 'exact',  'methods' => 'GET,HEAD,POST'],
            // Sidebar unread bubbles (polled).
            ['path' => '/nav-unread.php',              'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            // Gamification and flashcards.
            ['path' => '/badges.php',                  'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/leaderboard.php',             'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/flashcards.php',              'match_type' => 'exact',  'methods' => 'GET,HEAD,POST'],
            ['path' => '/flashcard-add.php',           'match_type' => 'exact',  'methods' => 'GET,HEAD,POST'],
            ['path' => '^/mail[a-z-]*\\.php$',         'match_type' => 'regex',  'methods' => 'GET,HEAD,POST'],
            // Installable web app. The service worker (sw.js) must sit in the
            // web root to take the whole site as its scope.
            ['path' => '/manifest.php',                'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            // Push notifications; push-pending.php is fetched by the service worker.
            ['path' => '/push-subscribe.php',          'match_type' => 'exact',  'methods' => 'POST'],
            ['path' => '/push-pending.php',            'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/sw.js',                       'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/favicon.ico',                 'match_type' => 'exact',  'methods' => 'GET,HEAD'],
            ['path' => '/robots.txt',                  'match_type' => 'exact',  'methods' => 'GET,HEAD'],
        ];
    }

    /**
     * Field names the code sends to pages whose parameters are checked. Add a
     * new form field here, or the enforced model will refuse it.
     *
     * @return array<string, string[]>
     */
    public static function baselineParams(): array
    {
        return [
            '/profile.php' => ['action', 'code', 'current_password', 'new_password', 'first_name', 'last_name',
                'personal_email', 'push_discussions', 'push_email', 'push_chat',
                'token_label', 'token_days', 'token_ips', 'token_scopes', 'token_id', 'must_change'],
            '/impersonate.php' => ['return'],
            '/media.php' => ['download'],
            '/admin/analytics.php' => ['action', 'one', 'pair'],
            '/admin/api.php' => ['action', 'download', 'label', 'token_id', 'rate_per_minute', 'certificate',
                'email', 'first_name', 'last_name', 'mcp_enabled', 'allowed_ips', 'days'],
            '/admin/audit.php' => ['action', 'export', 'from', 'page', 'q', 'to'],
            '/admin/backup.php' => ['action', 'file', 'backup_file', 'download', 'progress', 'progress_token'],
            '/admin/email.php' => ['access_request_notify_email'],
            '/admin/groups.php' => ['channel_name', 'channel_description', 'course', 'risk_days', 'tab', 'view'],
            '/admin/integrations.php' => ['alt_domains', 'button_label', 'chat_url', 'client_id', 'client_secret',
                'course_channels', 'force_logout', 'label', 'mail_enabled', 'mapping_id', 'scopes', 'tenant_id', 'token_id',
                'allowed_ips', 'days'],
            '/admin/lockdown.php' => ['act_beat', 'act_console', 'act_media', 'act_window', 'export',
                'sess_absolute', 'sess_idle', 'sess_rotate'],
            '/admin/media.php' => ['course', 'course_name', 'media_id', 'name'],
            '/admin/teams.php' => ['allow_message_edit'],
            '/admin/users.php' => ['confirm_phrase', 'drip_start_at', 'export', 'no_drip', 'sso_link'],
            '/auth/login.php' => ['exists'],
            '/courses/view.php' => ['action', 'course_id', 'course_token', 'message', 'message_id', 'parent_id',
                'q', 'return', 'subject', 'c', 'completed', 'preview'],
            '/courses/edit.php' => ['course_id', 'return', 'allow_access_request', 'certificate_hours',
                'enrollment_closed_message', 'enrollment_open', 'order'],
            '/courses/manage.php' => ['confirm_phrase', 'direction'],
            '/courses/people.php' => ['show'],
            // Answers post as answer[<question key>], so one name covers any form.
            '/courses/request-access.php' => ['c', 'submitted', 'answer'],
            '/courses/access-form.php' => ['c', 'edit', 'action', 'question_key', 'label', 'help', 'section',
                'qtype', 'choices', 'required', 'enabled', 'dir', 'template', 'confirm_phrase'],
            '/courses/teams-messages.php' => ['id'],
            '/courses/teams-post.php' => ['course_token', 'message', 'message_id', 'parent_id', 'subject'],
            '/lessons/edit.php' => ['attachment_files', 'captions_file', 'lab_private_nets',
                'attachment_ids', 'attachment_remove', 'captions_default', 'captions_label', 'captions_lang',
                'captions_media_id', 'captions_remove', 'lab_companion', 'lab_idle', 'lab_image', 'lab_login_note',
                'lab_login_user', 'lab_net', 'lab_nodes', 'lab_pool', 'lab_protocol', 'lab_ttl', 'lab_type'],
            '/lessons/view.php' => ['q', 'attempt', 'hl', 'preview', 'stay'],
            '/lessons/assessment-edit.php' => ['accept', 'dir', 'remediation_lesson_id', 'tf_correct'],
            '/lessons/assessment-submit.php' => ['file', 'action', 'q', 'submission_id'],
            '/lessons/gradebook.php' => ['action', 'c', 'feedback', 'points', 'score', 'submission',
                'submission_id', 'user_id'],
            '/lessons/guac-connections.php' => ['c'],
            '/lessons/exam-status.php' => ['c', 'console'],
            '/lessons/vmlab-status.php' => ['c', 'console'],
        ];
    }

    /** Add missing baseline paths and field names to the stored allowlist. Idempotent. */
    public static function syncBaseline(): void
    {
        foreach (self::baselinePaths() as $b) {
            Database::run(
                'INSERT INTO waf_allowlist (path, match_type, methods, params, check_params, source)
                 VALUES (?, ?, ?, NULL, 0, "baseline")
                 ON DUPLICATE KEY UPDATE methods = VALUES(methods)',
                [$b['path'], $b['match_type'], $b['methods']]
            );
        }
        foreach (self::baselineParams() as $path => $names) {
            $row = Database::run('SELECT params, check_params FROM waf_allowlist WHERE path = ?', [$path])->fetch();
            if (!$row || (int) $row['check_params'] !== 1) {
                continue;
            }
            // Rows may hold "name[]"; the rule accepts brackets after a name anyway.
            $have   = str_replace('[]', '', (string) ($row['params'] ?? ''));
            $merged = self::mergeCsv($have, implode(',', $names));
            if ($merged !== (string) ($row['params'] ?? '')) {
                Database::run('UPDATE waf_allowlist SET params = ? WHERE path = ?', [$merged, $path]);
            }
        }
    }

    // ------------------------------------------------------- whitelist rules
    /** @return array<int, array> */
    public static function listWhitelist(): array
    {
        return Database::run('SELECT * FROM waf_whitelist_rules ORDER BY rule_id')->fetchAll();
    }

    public static function addWhitelist(string $uri, string $matchType, string $directive, ?string $description): bool
    {
        $uri = trim($uri);
        if ($uri === '' || !self::safePath($uri)) {
            return false;
        }
        $matchType = in_array($matchType, ['beginsWith', 'contains', 'streq', 'rx'], true) ? $matchType : 'beginsWith';
        $directive = self::safeDirective($directive);
        Database::run(
            'INSERT INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source)
             VALUES (?, ?, ?, ?, 1, ?, ?)',
            [self::nextRuleId(), $matchType, $uri, $directive, $description !== '' ? $description : null, 'manual']
        );
        return true;
    }

    public static function deleteWhitelist(int $id): void
    {
        // Seeded defaults can be deactivated but not deleted.
        Database::run("DELETE FROM waf_whitelist_rules WHERE id = ? AND source <> 'default'", [$id]);
    }

    public static function setWhitelistActive(int $id, bool $active): void
    {
        Database::run('UPDATE waf_whitelist_rules SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
    }

    // ------------------------------------------------------------- IP rules
    /** @return array<int, array> */
    public static function listIpRules(): array
    {
        return Database::run('SELECT * FROM waf_ip_rules ORDER BY mode, ip')->fetchAll();
    }

    public static function addIpRule(string $ip, string $mode, ?string $label, ?int $actorId): bool
    {
        $ip = trim($ip);
        if (!self::safeIp($ip)) {
            return false;
        }
        $mode = $mode === 'allow' ? 'allow' : 'block';
        Database::run(
            'INSERT INTO waf_ip_rules (ip, mode, label, created_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE mode = VALUES(mode), label = VALUES(label)',
            [$ip, $mode, $label !== '' ? $label : null, $actorId]
        );
        return true;
    }

    public static function deleteIpRule(int $id): void
    {
        Database::run('DELETE FROM waf_ip_rules WHERE id = ?', [$id]);
    }

    // ------------------------------------------------ allowlist model building
    /** @return array<int, array> */
    public static function listAllowlist(): array
    {
        return Database::run('SELECT * FROM waf_allowlist ORDER BY match_type, path')->fetchAll();
    }

    public static function allowlistCount(): int
    {
        return (int) Database::run('SELECT COUNT(*) FROM waf_allowlist WHERE is_active = 1')->fetchColumn();
    }

    public static function setAllowlistActive(int $id, bool $active): void
    {
        Database::run('UPDATE waf_allowlist SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
    }

    /**
     * Rebuild the allowlist from the baseline plus the learning log. Idempotent.
     *
     * @return array{baseline:int, learned:int, observed:int}
     */
    public static function rebuildAllowlist(): array
    {
        self::syncBaseline();

        $agg = [];
        if (is_file(self::LEARN_LOG) && ($fh = @fopen(self::LEARN_LOG, 'rb')) !== false) {
            while (($line = fgets($fh)) !== false) {
                $j = json_decode(trim($line), true);
                if (!is_array($j) || empty($j['p']) || !self::isLearnablePath((string) $j['p'])) {
                    continue;
                }
                $p = (string) $j['p'];
                $agg[$p]['m'][strtoupper((string) ($j['m'] ?? 'GET'))] = true;
                foreach ((array) ($j['a'] ?? []) as $a) {
                    $base = self::baseParamName((string) $a);
                    if ($base !== '') {
                        $agg[$p]['a'][$base] = true;
                    }
                }
            }
            fclose($fh);
        }

        $learned = 0;
        foreach ($agg as $p => $sets) {
            $methods = implode(',', array_keys($sets['m'] ?? ['GET' => true]));
            $params  = implode(',', array_keys($sets['a'] ?? []));
            $existing = Database::run('SELECT methods, params FROM waf_allowlist WHERE path = ?', [$p])->fetch();
            if ($existing) {
                $methods = self::mergeCsv((string) $existing['methods'], $methods);
                $params  = self::mergeCsv((string) ($existing['params'] ?? ''), $params);
                Database::run(
                    'UPDATE waf_allowlist
                     SET methods = ?, params = ?, check_params = ?, hits = hits + 1 WHERE path = ?',
                    [$methods, $params !== '' ? $params : null, $params !== '' ? 1 : 0, $p]
                );
            } else {
                Database::run(
                    'INSERT INTO waf_allowlist (path, match_type, methods, params, check_params, source)
                     VALUES (?, "exact", ?, ?, ?, "learned")',
                    [$p, $methods, $params !== '' ? $params : null, $params !== '' ? 1 : 0]
                );
                $learned++;
            }
        }

        return ['baseline' => count(self::baselinePaths()), 'learned' => $learned, 'observed' => count($agg)];
    }

    /** Only .php endpoints and the root are learned. */
    private static function isLearnablePath(string $p): bool
    {
        if ($p === '/') {
            return true;
        }
        if (str_starts_with($p, '/assets/') || str_starts_with($p, '/lab/')) {
            return false;
        }
        return self::isPlainScriptPath($p);
    }

    /**
     * A script path made only of characters that are inert in a rule file.
     * Learned paths come from unauthenticated requests, so this must stay strict.
     */
    private static function isPlainScriptPath(string $p): bool
    {
        return (bool) preg_match('~^/[A-Za-z0-9_./-]{1,200}\.php$~', $p) && !str_contains($p, '..')
            && substr_count($p, '.php') === 1;
    }

    /** The parameter name before any bracket, or '' if invalid. */
    private static function baseParamName(string $a): string
    {
        $a = trim($a);
        $b = strpos($a, '[');
        if ($b !== false) {
            $a = substr($a, 0, $b);
        }
        return preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $a) ? $a : '';
    }

    private static function mergeCsv(string $a, string $b): string
    {
        $set = [];
        foreach (array_merge(explode(',', $a), explode(',', $b)) as $v) {
            $v = trim($v);
            if ($v !== '') {
                $set[$v] = true;
            }
        }
        ksort($set);
        return implode(',', array_keys($set));
    }

    /** Render lms-allowlist.conf from the allowlist table. */
    public static function generatePositiveConf(): string
    {
        $mode = self::positiveMode();
        $head = "# Generated by Lockdown. Positive security model (allowlist).\n";
        if ($mode === 'Off') {
            return $head . "# Disabled.\n";
        }
        // DetectionOnly logs but never blocks, even if the CRS engine is On.
        $act = $mode === 'On' ? 'deny,status:403,log,auditlog' : 'pass,log,auditlog';

        $rows = array_filter(self::listAllowlist(), static fn ($r) => (int) $r['is_active'] === 1);

        $alts = [];
        foreach ($rows as $r) {
            $path = (string) $r['path'];
            switch ($r['match_type']) {
                case 'regex':  $alts[] = $path; break;
                case 'prefix': $alts[] = '^' . preg_quote($path, '~'); break;
                default:       $alts[] = '^' . preg_quote($path, '~') . '$'; break; // exact
            }
        }
        $pathRe = $alts === [] ? '^\x00$' : implode('|', $alts);

        $lines = [$head];
        $lines[] = '# 1) Method allowlist (SCIM is the only path using PUT/PATCH/DELETE).';
        $lines[] = 'SecRule REQUEST_METHOD "!@rx ^(GET|HEAD|POST|OPTIONS)$" '
                 . '"id:13001,phase:1,' . $act . ',chain,'
                 . 'msg:\'LMS positive model: method not allowed\',logdata:\'%{REQUEST_METHOD} %{REQUEST_FILENAME}\'"';
        $lines[] = '    SecRule REQUEST_FILENAME "!@rx ^/scim/" "t:none"';
        $lines[] = '';
        $lines[] = '# 2) Path allowlist: deny any path outside the known application surface.';
        $lines[] = 'SecRule REQUEST_FILENAME "!@rx (' . self::escape($pathRe) . ')" '
                 . '"id:13002,phase:1,' . $act . ','
                 . 'msg:\'LMS positive model: path not allowed\',logdata:\'%{REQUEST_FILENAME}\'"';
        $lines[] = '';
        $lines[] = '# 3) Per-path parameter allowlist.';

        $id = 13100;
        foreach ($rows as $r) {
            if ((int) $r['check_params'] !== 1 || $r['match_type'] !== 'exact') {
                continue;
            }
            $params = array_filter(array_map('trim', explode(',', (string) $r['params'])));
            if ($params === []) {
                continue;
            }
            $params = array_values(array_unique(array_merge($params, self::ALWAYS_ALLOWED_PARAMS)));
            $names = implode('|', array_map(static fn ($n) => preg_quote($n, '~'), $params));
            $path  = self::escape((string) $r['path']);
            // Re-checked at render time: stored rows are not trusted.
            if (!self::isPlainScriptPath($path)) {
                continue;
            }
            // The action sits on the chain starter and fires only when the
            // chained ARGS_NAMES rule also matches.
            $lines[] = 'SecRule REQUEST_FILENAME "@streq ' . $path . '" '
                     . '"id:' . $id . ',phase:2,' . $act . ',t:none,chain,'
                     . 'msg:\'LMS positive model: unexpected parameter\',logdata:\'%{REQUEST_FILENAME} %{MATCHED_VAR_NAME}\'"';
            $lines[] = '    SecRule ARGS_NAMES "!@rx ^(' . $names . ')(\\[.*)?$" "t:none"';
            $id++;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Credential fields, exempt from injection scanning: they are hashed or
     * encrypted, never rendered, and a false positive locks the person out.
     */
    private const CREDENTIAL_ARGS = [
        'password', 'new_password', 'current_password', 'conn_password',
        'guac_password', 'guac_totp_secret', 'secret', 'client_secret',
        'ms_secret', 'ts_secret_key',
    ];

    /** CRS rule families that inspect argument values. */
    private const CREDENTIAL_EXEMPT_TAGS = [
        'attack-sqli', 'attack-xss', 'attack-rce', 'attack-lfi', 'attack-rfi',
        'attack-injection-generic',
    ];

    /** Rules applied after the CRS is loaded: the credential exemption. */
    public static function generatePostCrsConf(): string
    {
        $lines = [
            '# Generated by Lockdown. Applied after the CRS rules are loaded.',
            '#',
            '# Credential values are exempted from the argument-inspecting attack',
            '# rules. A password is hashed, never rendered and never concatenated',
            '# into a statement, so one that looks like an injection is still just',
            '# a password, and refusing it locks a person out with a 403 that no',
            '# part of the interface can explain.',
            '',
        ];
        foreach (self::CREDENTIAL_EXEMPT_TAGS as $tag) {
            foreach (self::CREDENTIAL_ARGS as $arg) {
                $lines[] = 'SecRuleUpdateTargetByTag "' . $tag . '" "!ARGS:' . $arg . '"';
            }
            $lines[] = '';
        }
        return implode("\n", $lines) . "\n";
    }

    // --------------------------------------------------- config generation
    /** Render the rule files and request a reload. False if the directory is not writable. */
    public static function generate(): bool
    {
        if (!is_dir(self::LMS_DIR) || !is_writable(self::LMS_DIR)) {
            return false;
        }

        // 1. Engine mode.
        self::writeFile(self::LMS_DIR . '/lms-engine.conf',
            "# Generated by Lockdown. Runtime ModSecurity engine mode.\n"
            . 'SecRuleEngine ' . self::engineMode() . "\n");

        // 2. Whitelist (path exclusions + IP rules), evaluated before the CRS.
        $lines = ["# Generated by Lockdown. Do not edit by hand.\n"];
        foreach (self::listWhitelist() as $r) {
            if ((int) $r['is_active'] !== 1) {
                continue;
            }
            $lines[] = sprintf(
                'SecRule REQUEST_URI "@%s %s" "id:%d,phase:%d,pass,nolog,%s"',
                $r['match_type'],
                self::escape((string) $r['uri']),
                (int) $r['rule_id'],
                (int) $r['phase'],
                self::escape((string) $r['directive'])
            );
        }
        $ipId = 12000;
        foreach (self::listIpRules() as $ip) {
            $ipId++;
            if ($ip['mode'] === 'allow') {
                $lines[] = sprintf(
                    'SecRule REMOTE_ADDR "@ipMatch %s" "id:%d,phase:1,pass,nolog,allow,ctl:ruleEngine=Off"',
                    self::escape((string) $ip['ip']), $ipId
                );
            } else {
                $lines[] = sprintf(
                    'SecRule REMOTE_ADDR "@ipMatch %s" "id:%d,phase:1,deny,status:403,log,msg:\'IP blocked by Lockdown\'"',
                    self::escape((string) $ip['ip']), $ipId
                );
            }
        }
        self::writeFile(self::LMS_DIR . '/lms-whitelist.conf', implode("\n", $lines) . "\n");

        // 3. Post-CRS adjustments. Must be included after the CRS rules:
        //    SecRuleUpdateTargetByTag edits rules that are already loaded.
        self::writeFile(self::LMS_DIR . '/lms-scanner.conf', self::generatePostCrsConf());

        // 4. Positive security model (allowlist).
        self::writeFile(self::LMS_DIR . '/lms-allowlist.conf', self::generatePositiveConf());

        self::requestReload();
        return true;
    }

    public static function requestReload(): void
    {
        @file_put_contents(self::RELOAD_REQ, date('c') . "\n");
    }

    /** @return array{state:string, detail:string, pending:bool} */
    public static function reloadStatus(): array
    {
        $pending = is_file(self::RELOAD_REQ);
        $state = 'unknown';
        $detail = '';
        if (is_file(self::RELOAD_STATUS)) {
            $raw = (string) @file_get_contents(self::RELOAD_STATUS);
            $state = str_starts_with($raw, 'ok') ? 'ok' : (str_starts_with($raw, 'error') ? 'error' : 'unknown');
            $detail = trim($raw);
        }
        return ['state' => $state, 'detail' => $detail, 'pending' => $pending];
    }

    // ------------------------------------------------- audit log learning
    /**
     * Ingest new lines of the ModSecurity audit log as learned patterns and
     * events. Returns the number of events added.
     */
    public static function learnFromAudit(int $maxLines = 5000): int
    {
        if (!is_file(self::AUDIT_LOG)) {
            return 0;
        }
        $offset = (int) Settings::get('waf_audit_offset', '0');
        $size   = (int) @filesize(self::AUDIT_LOG);
        if ($size < $offset) {
            $offset = 0; // log rotated/truncated
        }
        $fh = @fopen(self::AUDIT_LOG, 'rb');
        if ($fh === false) {
            return 0;
        }
        fseek($fh, $offset);

        $events = 0;
        $read = 0;
        while ($read < $maxLines && ($line = fgets($fh)) !== false) {
            $read++;
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $j = json_decode($line, true);
            if (!is_array($j)) {
                continue;
            }
            $events += self::ingestAuditEntry($j);
        }
        $newOffset = ftell($fh);
        fclose($fh);
        Settings::set('waf_audit_offset', (string) $newOffset);
        return $events;
    }

    private static function ingestAuditEntry(array $j): int
    {
        $tx     = $j['transaction'] ?? [];
        $ip     = (string) ($tx['client_ip'] ?? ($tx['remote_address'] ?? ($j['client_ip'] ?? '')));
        $req    = $tx['request'] ?? ($j['request'] ?? []);
        $method = (string) ($req['method'] ?? '');
        $uri    = (string) ($req['uri'] ?? '');
        // Usually only a request line is present ("GET /path HTTP/1.1").
        if (($method === '' || $uri === '') && !empty($req['request_line'])) {
            $parts  = explode(' ', (string) $req['request_line']);
            $method = $method !== '' ? $method : ($parts[0] ?? '');
            $uri    = $uri !== '' ? $uri : ($parts[1] ?? '');
        }
        $messages = $j['audit_data']['messages'] ?? ($j['messages'] ?? []);
        if (!is_array($messages) || $messages === []) {
            return 0;
        }

        $count = 0;
        foreach ($messages as $m) {
            $text = is_array($m) ? (string) ($m['message'] ?? '') . ' ' . json_encode($m['details'] ?? []) : (string) $m;
            $ruleId = self::extract($text, '/\bid[ "\':]+(\d+)/');
            $msg    = self::extract($text, '/\bmsg[ "\':]+([^"\]]+)/');
            $sev    = self::extract($text, '/\bseverity[ "\':]+([A-Za-z0-9]+)/');
            if ($ruleId === null && $msg === null) {
                continue;
            }

            Database::run(
                'INSERT INTO waf_learned_patterns (method, uri, rule_id, sample_ip)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = NOW(), sample_ip = VALUES(sample_ip)',
                [substr($method, 0, 10), substr($uri, 0, 512), $ruleId, $ip !== '' ? $ip : null]
            );
            Database::run(
                'INSERT INTO waf_block_events (client_ip, method, uri, rule_id, message, severity)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$ip !== '' ? $ip : null, substr($method, 0, 10), substr($uri, 0, 512),
                 $ruleId, $msg !== null ? substr($msg, 0, 512) : null, $sev]
            );
            $count++;
        }
        return $count;
    }

    /** Turn a learned pattern into a detection-only whitelist rule for its path. */
    public static function promoteLearned(int $learnedId): bool
    {
        $row = Database::run('SELECT * FROM waf_learned_patterns WHERE id = ?', [$learnedId])->fetch();
        if (!$row) {
            return false;
        }
        $path = parse_url((string) $row['uri'], PHP_URL_PATH) ?: (string) $row['uri'];
        $ok = self::addWhitelist($path, 'beginsWith', 'ctl:ruleEngine=DetectionOnly',
            'Learned from ' . ($row['rule_id'] ?? 'audit'));
        if ($ok) {
            Database::run('UPDATE waf_learned_patterns SET promoted = 1 WHERE id = ?', [$learnedId]);
        }
        return $ok;
    }

    // ------------------------------------------------------------- reporting
    /** @return array<int, array> */
    public static function learnedPatterns(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        return Database::run(
            'SELECT * FROM waf_learned_patterns ORDER BY hits DESC, last_seen DESC LIMIT ' . $limit
        )->fetchAll();
    }

    /** @return array<int, array> */
    public static function recentEvents(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        return Database::run(
            'SELECT * FROM waf_block_events ORDER BY event_time DESC LIMIT ' . $limit
        )->fetchAll();
    }

    public static function eventCount(): int
    {
        return (int) Database::run('SELECT COUNT(*) FROM waf_block_events')->fetchColumn();
    }

    public static function positiveEventCount(): int
    {
        return (int) Database::run(
            "SELECT COUNT(*) FROM waf_block_events WHERE message LIKE 'LMS positive model%'"
        )->fetchColumn();
    }

    /** @return array<int, array> Most recent positive-model detections. */
    public static function recentPositiveEvents(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));
        return Database::run(
            "SELECT * FROM waf_block_events WHERE message LIKE 'LMS positive model%'
             ORDER BY event_time DESC LIMIT " . $limit
        )->fetchAll();
    }

    // ------------------------------------------------- export / clear
    public static function auditLogPath(): string
    {
        return self::AUDIT_LOG;
    }

    public static function auditLogSize(): int
    {
        return is_file(self::AUDIT_LOG) ? (int) @filesize(self::AUDIT_LOG) : 0;
    }

    public static function exportEventsCsv($handle): void
    {
        fputcsv($handle, ['event_time', 'client_ip', 'method', 'uri', 'rule_id', 'severity', 'message']);
        $rows = Database::run('SELECT * FROM waf_block_events ORDER BY event_time DESC')->fetchAll();
        foreach ($rows as $e) {
            fputcsv($handle, Security::csvRow([
                $e['event_time'], $e['client_ip'], $e['method'], $e['uri'],
                $e['rule_id'], $e['severity'], $e['message'],
            ]));
        }
    }

    /** Truncate the raw audit log and rewind the ingest offset. */
    public static function clearAuditLog(): void
    {
        // The log is root-owned; the root watcher empties it on this request.
        @file_put_contents('/persistent/modsecurity/requests/audit-clear.request', date('c') . "\n");
        Settings::set('waf_audit_offset', '0');
    }

    public static function clearEvents(): void
    {
        Database::run('DELETE FROM waf_block_events');
    }

    /** Days of detection events to keep. 0 or less keeps them forever. */
    private const EVENT_RETENTION_DAYS = 90;

    /** Rows removed per statement, so a large backlog never locks the table. */
    private const PRUNE_CHUNK = 5000;

    /**
     * Delete detection events past the retention window, in chunks. Returns
     * the number removed. The waf_event_retention_days setting overrides the window.
     */
    public static function pruneEvents(): int
    {
        $days = (int) Settings::get('waf_event_retention_days', (string) self::EVENT_RETENTION_DAYS);
        if ($days <= 0) {
            return 0;
        }

        $total = 0;
        do {
            // event_time is UTC
            $n = Database::run(
                'DELETE FROM waf_block_events
                  WHERE event_time < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)
                  ORDER BY event_time
                  LIMIT ' . self::PRUNE_CHUNK,
                [$days]
            )->rowCount();
            $total += $n;
        } while ($n === self::PRUNE_CHUNK);

        return $total;
    }

    public static function clearLearned(): void
    {
        Database::run('DELETE FROM waf_learned_patterns');
    }

    // --------------------------------------------------------------- helpers
    private static function nextRuleId(): int
    {
        $max = (int) Database::run('SELECT COALESCE(MAX(rule_id), 0) FROM waf_whitelist_rules')->fetchColumn();
        return max(20000, $max + 1);
    }

    private static function extract(string $text, string $pattern): ?string
    {
        return preg_match($pattern, $text, $m) ? trim($m[1]) : null;
    }

    /** Only the ctl directives Lockdown offers; anything else becomes DetectionOnly. */
    private static function safeDirective(string $directive): string
    {
        $allowed = [
            'ctl:ruleEngine=DetectionOnly',
            'ctl:ruleEngine=Off',
            // For large uploads: SecRequestBodyLimit is enforced by the body
            // processor, so DetectionOnly does not exempt them.
            'ctl:requestBodyAccess=Off',
            'pass',
        ];
        return in_array($directive, $allowed, true) ? $directive : 'ctl:ruleEngine=DetectionOnly';
    }

    /** A request path safe to embed in a SecRule operator argument. */
    private static function safePath(string $path): bool
    {
        return (bool) preg_match('~^[A-Za-z0-9_./?&=%:\-]{1,255}$~', $path);
    }

    private static function safeIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        // CIDR
        if (preg_match('~^([0-9a-fA-F:.]+)/(\d{1,3})$~', $ip, $m)) {
            // The prefix must fit the address family, or the generated rule fails to load.
            if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return (int) $m[2] <= 32;
            }
            return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int) $m[2] <= 128;
        }
        return false;
    }

    /** Escape a value going inside a double-quoted SecRule token. */
    private static function escape(string $v): string
    {
        return str_replace(['"', "\n", "\r"], '', $v);
    }

    private static function writeFile(string $path, string $contents): void
    {
        @file_put_contents($path, $contents, LOCK_EX);
    }
}
