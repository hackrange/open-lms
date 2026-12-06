<?php
/**
 * Private networks a "Full internet" lab may reach.
 *
 *  - lab_private_restrict = 1 (default): a Full internet lab reaches the public
 *    internet and the listed CIDRs only.
 *  - lab_private_restrict = 0: no limit on private networks. Link-local and
 *    cloud metadata addresses stay refused either way.
 *  - lab_private_all = 1: every lab reaches the listed CIDRs, whatever its
 *    internet mode.
 *
 * The list is pushed to each node's broker and enforced by the node's guard
 * firewall (labs/scripts/lab-node-guard.sh).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class LabPrivateNetService
{
    private const RESTRICT = 'lab_private_restrict';
    private const CIDRS    = 'lab_private_cidrs';
    private const ALL_LABS = 'lab_private_all';
    public const MAX_ENTRIES = 64;

    public static function restricted(): bool
    {
        // Restricted by default.
        return Settings::get(self::RESTRICT, '1') === '1';
    }

    /** True when every lab may reach the approved networks. Off by default. */
    public static function allLabs(): bool
    {
        return Settings::get(self::ALL_LABS, '0') === '1';
    }

    /** @return list<string> canonical CIDRs */
    public static function cidrs(): array
    {
        return self::parse((string) Settings::get(self::CIDRS, ''))['valid'];
    }

    /**
     * One IPv4 address or CIDR in canonical network form, or null. Prefixes
     * shorter than /8 are refused, so a typo like /0 cannot open everything.
     */
    public static function normalize(string $entry): ?string
    {
        $entry = trim($entry);
        if (!preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?$/', $entry, $m)) {
            return null;
        }
        $bits = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 32;
        if ($bits < 8 || $bits > 32) {
            return null;
        }
        $ip = 0;
        for ($i = 1; $i <= 4; $i++) {
            $octet = (int) $m[$i];
            if ($octet > 255) {
                return null;
            }
            $ip = ($ip << 8) | $octet;
        }
        $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        return long2ip($ip & $mask) . '/' . $bits;
    }

    /**
     * Split free text on lines, commas or spaces.
     *
     * @return array{valid: list<string>, invalid: list<string>}
     */
    public static function parse(string $text): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $cidr = self::normalize($entry);
            if ($cidr === null) {
                $invalid[] = mb_substr($entry, 0, 40);
            } elseif (!in_array($cidr, $valid, true)) {
                $valid[] = $cidr;
            }
        }
        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * Nothing is stored when any entry is malformed.
     *
     * @return list<string> the entries that were refused (empty on success)
     */
    public static function save(bool $restrict, string $text, bool $allLabs = false): array
    {
        $parsed = self::parse($text);
        if ($parsed['invalid'] !== []) {
            return $parsed['invalid'];
        }
        if (count($parsed['valid']) > self::MAX_ENTRIES) {
            return ['more than ' . self::MAX_ENTRIES . ' entries'];
        }
        Settings::set(self::CIDRS, implode("\n", $parsed['valid']));
        Settings::set(self::RESTRICT, $restrict ? '1' : '0');
        Settings::set(self::ALL_LABS, $allLabs ? '1' : '0');
        return [];
    }

    /** What a node's broker is sent. */
    public static function payload(): array
    {
        return ['restrict' => self::restricted(), 'cidrs' => self::cidrs(), 'all' => self::allLabs()];
    }
}
