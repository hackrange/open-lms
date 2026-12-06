<?php
/**
 * Mints noVNC console sessions for exam VMs and writes the two Apache
 * RewriteMaps the /pve-vnc/ reverse proxy reads:
 *   routes.map : <ticket> <pve-host:port/api2/.../vncwebsocket>
 *   cookie.map : <ticket> <PVE login cookie>   (server-side only)
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PveConsole
{
    private const DIR       = '/persistent/pvevnc';
    private const SESSIONS  = self::DIR . '/sessions.json';
    private const ROUTES    = self::DIR . '/routes.map';
    private const COOKIES   = self::DIR . '/cookie.map';
    private const TTL       = 120; // seconds a ticket is valid to (re)connect

    /**
     * Open a console for $vmid. Returns ['ticket','port','vncticket','vmid'] or null.
     * Caller must authorize $uid for $vmid first.
     */
    public static function open(?array $node, int $vmid, int $uid): ?array
    {
        $c = PveBrokerClient::console($node, $vmid);
        if (!is_array($c) || empty($c['port']) || empty($c['vncticket'])
            || empty($c['cookie']) || empty($c['pve_host']) || empty($c['node'])) {
            return null;
        }
        // The proxy needs the pinned Proxmox certificate before it will connect.
        if (NodeTls::ensureCertFor(NodeTls::pveConsoleBase((string) $c['pve_host']), $node['console_fingerprint'] ?? null)) {
            WafService::requestReload();
        }
        $backend = $c['pve_host'] . '/api2/json/nodes/' . $c['node']
                 . '/qemu/' . $vmid . '/vncwebsocket';
        // Map values are whitespace-separated; reject anything with whitespace.
        if (strpbrk($backend, " \t\r\n") !== false
            || strpbrk((string) $c['cookie'], " \t\r\n") !== false) {
            return null;
        }

        $ticket   = bin2hex(random_bytes(16)); // 32 lowercase hex, matches Apache regex
        $sessions = self::load();
        $sessions[] = [
            'ticket'  => $ticket,
            'uid'     => $uid,
            'vmid'    => $vmid,
            'backend' => $backend,
            'cookie'  => (string) $c['cookie'],
            'expires' => time() + self::TTL,
        ];
        self::save($sessions);      // prunes expired inside
        self::writeMaps($sessions);

        return [
            'ticket'    => $ticket,
            'port'      => (string) $c['port'],
            'vncticket' => (string) $c['vncticket'],
            'vmid'      => $vmid,
        ];
    }

    /** @return array<int,array> non-expired sessions */
    private static function load(): array
    {
        if (!is_readable(self::SESSIONS)) {
            return [];
        }
        $rows = json_decode((string) @file_get_contents(self::SESSIONS), true);
        if (!is_array($rows)) {
            return [];
        }
        $now = time();
        return array_values(array_filter($rows, static fn($r) =>
            is_array($r) && (int) ($r['expires'] ?? 0) > $now));
    }

    private static function save(array $sessions): void
    {
        if (!is_dir(self::DIR)) {
            @mkdir(self::DIR, 0770, true);
        }
        $now  = time();
        $keep = array_values(array_filter($sessions, static fn($r) =>
            is_array($r) && (int) ($r['expires'] ?? 0) > $now));
        self::atomicWrite(self::SESSIONS, json_encode($keep), 0640);
    }

    private static function writeMaps(array $sessions): void
    {
        $now = time();
        $routes = '';
        $cookies = '';
        foreach ($sessions as $r) {
            if (!is_array($r) || (int) ($r['expires'] ?? 0) <= $now) {
                continue;
            }
            $t = (string) ($r['ticket'] ?? '');
            $b = (string) ($r['backend'] ?? '');
            $c = (string) ($r['cookie'] ?? '');
            if (preg_match('/^[a-f0-9]{32}$/', $t) !== 1) {
                continue;
            }
            if ($b === '' || $c === '' || strpbrk($b . $c, " \t\r\n") !== false) {
                continue;
            }
            $routes  .= $t . ' ' . $b . "\n";
            $cookies .= $t . ' ' . $c . "\n";
        }
        self::atomicWrite(self::ROUTES, $routes, 0640);
        self::atomicWrite(self::COOKIES, $cookies, 0640);
    }

    private static function atomicWrite(string $path, string $data, int $mode): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, $mode);
        @rename($tmp, $path); // atomic; Apache never sees a partial file
    }
}
