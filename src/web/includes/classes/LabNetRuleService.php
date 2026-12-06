<?php
/**
 * Lab internet-access rules: 'none', 'full', or a named domain allowlist
 * served by the node's Squid gateway.
 *
 *  - The built-in "Kali package mirrors" rule uses the static gateway port 3128.
 *  - Admin rules live in the labs.net_rules setting, each on its own port
 *    (3130+), and are synced to every node.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class LabNetRuleService
{
    private const SETTING      = 'labs.net_rules';
    private const KALI_SETTING = 'labs.net_rule_kali';
    private const KALI_SLUG    = 'kali-mirrors';
    private const KALI_PORT    = 3128;
    private const PORT_MIN     = 3130;
    private const PORT_MAX     = 3199;

    /** Slugs an admin rule may not use. */
    private const RESERVED = ['none', 'full', 'apt', 'kali-mirrors'];

    private static function kaliDefaults(): array
    {
        return [
            'slug'    => self::KALI_SLUG,
            'name'    => 'Kali package mirrors',
            'domains' => ['.kali.org', '.kali.download', '.debian.org'],
            'apt_pin' => 'https://kali.download/kali',
            'port'    => self::KALI_PORT,
            'nat'     => false,
            'builtin' => true,
        ];
    }

    /** The built-in Kali rule; only its domains and apt pin are editable. */
    public static function kaliRule(): array
    {
        $rule = self::kaliDefaults();
        $raw  = Settings::get(self::KALI_SETTING);
        if ($raw !== null && $raw !== '') {
            $o = json_decode($raw, true);
            if (is_array($o)) {
                if (isset($o['domains'])) {
                    $d = self::cleanDomains((array) $o['domains']);
                    if ($d !== []) {
                        $rule['domains'] = $d;
                    }
                }
                if (isset($o['apt_pin'])) {
                    $rule['apt_pin'] = (string) $o['apt_pin'];
                }
            }
        }
        return $rule;
    }

    /** Admin-defined rules, keyed by slug. */
    public static function customRules(): array
    {
        $raw = Settings::get(self::SETTING);
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $rules = [];
        foreach ($decoded as $r) {
            if (!is_array($r) || empty($r['slug'])) {
                continue;
            }
            $slug = (string) $r['slug'];
            $rules[$slug] = [
                'slug'    => $slug,
                'name'    => (string) ($r['name'] ?? $slug),
                'domains' => self::cleanDomains((array) ($r['domains'] ?? [])),
                'apt_pin' => (string) ($r['apt_pin'] ?? ''),
                'port'    => (int) ($r['port'] ?? 0),
                'nat'     => !empty($r['nat']),
                'builtin' => false,
            ];
        }
        return $rules;
    }

    public static function rules(): array
    {
        return array_merge([self::KALI_SLUG => self::kaliRule()], self::customRules());
    }

    /** Options for the lesson editor's Internet access dropdown. */
    public static function modeOptions(): array
    {
        $opts = [
            'none' => 'None, fully isolated (default, most secure)',
            'full' => 'Full internet (use sparingly, invites abuse)',
        ];
        foreach (self::rules() as $slug => $rule) {
            $opts[$slug] = 'Allow only: ' . $rule['name']
                         . (!empty($rule['nat']) ? ' (+ lab services)' : '');
        }
        return $opts;
    }

    public static function isValidMode(string $mode): bool
    {
        if ($mode === 'apt') {
            return true; // legacy alias for kali-mirrors
        }
        return isset(self::modeOptions()[$mode]);
    }

    /**
     * Turn a stored net_mode into the broker's descriptor: 'mode' is
     * none|full|rule|filtered, and a rule adds 'slug', 'port', 'apt_pin'.
     * Unknown modes fail closed to 'none'.
     */
    public static function resolve(string $mode): array
    {
        if ($mode === 'full') {
            return ['mode' => 'full'];
        }
        if ($mode === 'apt') {
            $mode = 'kali-mirrors'; // legacy alias
        }
        $rules = self::rules();
        if (isset($rules[$mode]) && $rules[$mode]['port'] > 0) {
            $rule = $rules[$mode];
            return [
                // 'nat' = allowlist plus a route to the lab services host.
                'mode'    => !empty($rule['nat']) ? 'filtered' : 'rule',
                'slug'    => $rule['slug'],
                'port'    => (int) $rule['port'],
                'apt_pin' => (string) $rule['apt_pin'],
            ];
        }
        return ['mode' => 'none'];
    }

    /**
     * Create or update an admin rule. Returns the slug, or '' when the name is
     * blank or no domain is valid.
     */
    public static function saveRule(string $name, string $domainsText, string $aptPin, string $slug = '',
                                    bool $nat = false): string
    {
        $name    = trim($name);
        $domains = self::cleanDomains(preg_split('/[\s,]+/', trim($domainsText)) ?: []);
        if ($domains === []) {
            return '';
        }
        // Built-in rule: stored as an override of domains and apt pin.
        if (trim($slug) === self::KALI_SLUG) {
            Settings::set(self::KALI_SETTING, (string) json_encode(
                ['domains' => $domains, 'apt_pin' => trim($aptPin)], JSON_UNESCAPED_SLASHES
            ));
            return self::KALI_SLUG;
        }
        if ($name === '') {
            return '';
        }
        $custom = self::customRules();
        $slug   = trim($slug);
        if ($slug === '' || !isset($custom[$slug])) {
            $slug = self::uniqueSlug($name, $custom);
        }
        $port = isset($custom[$slug]) ? (int) $custom[$slug]['port'] : self::freePort($custom);
        $custom[$slug] = [
            'slug'    => $slug,
            'name'    => $name,
            'domains' => $domains,
            'apt_pin' => trim($aptPin),
            'port'    => $port,
            'nat'     => $nat,
            'builtin' => false,
        ];
        self::persist($custom);
        return $slug;
    }

    /** The built-in Kali rule cannot be removed. */
    public static function removeRule(string $slug): void
    {
        $slug = trim($slug);
        if ($slug === self::KALI_SLUG) {
            return;
        }
        $custom = self::customRules();
        unset($custom[$slug]);
        self::persist($custom);
    }

    /** Every rule to push to a node's gateway: slug, port and domains. */
    public static function syncPayload(): array
    {
        $out = [];
        foreach (self::rules() as $rule) {
            if ($rule['port'] <= 0 || $rule['domains'] === []) {
                continue;
            }
            $out[] = [
                'slug'    => $rule['slug'],
                'port'    => (int) $rule['port'],
                'domains' => array_values($rule['domains']),
            ];
        }
        return $out;
    }

    // --- helpers -------------------------------------------------------------

    /**
     * Keep valid domain patterns and drop any entry a wildcard in the list
     * already covers. Squid refuses to start when one ACL holds both
     * '.github.com' and 'github.com', which would take down every gateway.
     */
    private static function cleanDomains(array $domains): array
    {
        $out = [];
        foreach ($domains as $d) {
            $d = strtolower(trim((string) $d));
            if ($d !== '' && preg_match('/^[a-z0-9.*_-]+$/', $d)) {
                $out[$d] = true; // dedupe exact repeats
            }
        }
        $domains = array_keys($out);
        // Wildcards, keyed by the bare domain they cover.
        $wild = [];
        foreach ($domains as $d) {
            if ($d[0] === '.') {
                $wild[substr($d, 1)] = true;
            }
        }
        $kept = [];
        foreach ($domains as $d) {
            if ($d[0] !== '.') {
                // Covered by '.<itself>' or a wildcard on a parent domain?
                $covered = isset($wild[$d]);
                $parts   = explode('.', $d);
                while (!$covered && count($parts) > 1) {
                    array_shift($parts);
                    $covered = isset($wild[implode('.', $parts)]);
                }
                if ($covered) {
                    continue;
                }
            }
            $kept[] = $d;
        }
        return $kept;
    }

    private static function uniqueSlug(string $name, array $custom): string
    {
        $base = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9]+/', '-', strtolower($name))) ?? '', '-');
        if ($base === '') {
            $base = 'rule';
        }
        $slug = $base;
        $i    = 2;
        while (isset($custom[$slug]) || in_array($slug, self::RESERVED, true)) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    private static function freePort(array $custom): int
    {
        $used = array_map(static fn ($r) => (int) $r['port'], $custom);
        for ($p = self::PORT_MIN; $p <= self::PORT_MAX; $p++) {
            if (!in_array($p, $used, true)) {
                return $p;
            }
        }
        return self::PORT_MIN; // pool exhausted (not expected in practice)
    }

    private static function persist(array $custom): void
    {
        Settings::set(self::SETTING, (string) json_encode(array_values($custom), JSON_UNESCAPED_SLASHES));
    }
}
