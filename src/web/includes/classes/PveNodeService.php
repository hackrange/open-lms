<?php
/**
 * Registry of Proxmox lab servers (the pve_nodes table), each reached through
 * its own pve-broker.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PveNodeService
{
    // The broker places these two values in commands run on the Proxmox host.
    private const POOL_RE     = '/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,60}\z/';
    private const SNAPSHOT_RE = '/\A[A-Za-z][A-Za-z0-9_-]{1,39}\z/';

    /** Pool names, comma separated, in canonical form; '' for none; null when one is not a pool name. */
    public static function cleanPool(mixed $raw): ?string
    {
        if ($raw !== null && !is_string($raw)) {
            return null;
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return '';
        }
        $pools = array_map('trim', explode(',', $raw));
        foreach ($pools as $pool) {
            if (preg_match(self::POOL_RE, $pool) !== 1) {
                return null;
            }
        }
        $clean = implode(',', $pools);
        return strlen($clean) <= 120 ? $clean : null;
    }

    /** The snapshot name ('clean-baseline' when blank), or null when it is not a snapshot name. */
    public static function cleanSnapshot(mixed $raw): ?string
    {
        if ($raw !== null && !is_string($raw)) {
            return null;
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return 'clean-baseline';
        }
        return preg_match(self::SNAPSHOT_RE, $raw) === 1 ? $raw : null;
    }

    /** Why this broker URL cannot be saved, or null when it can. The LMS fetches it, so http and https only. */
    public static function brokerUrlError(mixed $raw): ?string
    {
        $url = is_string($raw) ? rtrim(trim($raw), '/') : '';
        if (strlen($url) > 255
            || preg_match('#\Ahttps?://(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.-]+)(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?\z#', $url) !== 1) {
            return 'The broker URL must be an http or https address, for example https://10.0.0.5:9440.';
        }
        return null;
    }

    /** Why this pool and snapshot cannot be used, or null when they can. */
    public static function inputError(array $in): ?string
    {
        if (self::cleanPool($in['pool'] ?? null) === null) {
            return 'The resource pool must be a Proxmox pool name (letters, digits, dot, dash and underscore, starting with a letter or digit, 61 characters at most). Separate several pools with commas.';
        }
        if (self::cleanSnapshot($in['snapshot'] ?? null) === null) {
            return 'The baseline snapshot must be a Proxmox snapshot name: 2 to 40 letters, digits, dashes and underscores, starting with a letter.';
        }
        return null;
    }

    /** One server row by id, or null. */
    public static function getNode(int $id): ?array
    {
        $r = Database::run('SELECT * FROM pve_nodes WHERE id = ?', [$id])->fetch();
        return $r ?: null;
    }

    /** The server a pooled VM lives on (falls back to the primary server). */
    public static function nodeForVmid(int $vmid): ?array
    {
        $r = Database::run(
            'SELECT n.* FROM pve_nodes n
               JOIN exam_vm_pool p ON p.pve_node_id = n.id
              WHERE p.vmid = ? AND n.enabled = 1',
            [$vmid]
        )->fetch();
        return $r ?: self::primary();
    }

    /** The lowest-id enabled server, used for node-agnostic calls (exam defs). */
    public static function primary(): ?array
    {
        $r = Database::run('SELECT * FROM pve_nodes WHERE enabled = 1 ORDER BY id LIMIT 1')->fetch();
        return $r ?: null;
    }

    /** @return array<int,array> all servers (enabled first, then by id). */
    public static function all(): array
    {
        return Database::run('SELECT * FROM pve_nodes ORDER BY enabled DESC, id')->fetchAll();
    }

    /** @return array<int,array> enabled servers only. */
    public static function enabled(): array
    {
        return Database::run('SELECT * FROM pve_nodes WHERE enabled = 1 ORDER BY id')->fetchAll();
    }

    /** Decrypted X-Broker-Token the LMS presents to this server's broker. */
    public static function brokerToken(array $node): string
    {
        return (string) (Encryption::decrypt((string) ($node['broker_token_enc'] ?? '')) ?? '');
    }

    /**
     * The Proxmox config for the server whose broker token this is, or null.
     * Constant-time match. The Proxmox API token is returned decrypted.
     *
     * @return array{node_id:int,name:string,pve_host:?string,pve_node:?string,pve_token:string,pool:?string,template_vmid:?int,snapshot:string,verify_ssl:bool}|null
     */
    public static function configForBrokerToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        foreach (self::enabled() as $n) {
            $stored = self::brokerToken($n);
            if ($stored !== '' && hash_equals($stored, $token)) {
                return [
                    'node_id'       => (int) $n['id'],
                    'name'          => (string) $n['name'],
                    'pve_host'      => $n['pve_host'] !== null ? (string) $n['pve_host'] : null,
                    'pve_node'      => $n['pve_node'] !== null ? (string) $n['pve_node'] : null,
                    'pve_token'     => (string) (Encryption::decrypt((string) ($n['pve_token_enc'] ?? '')) ?? ''),
                    'pool'          => $n['pool'] !== null ? (string) $n['pool'] : null,
                    'template_vmid' => $n['template_vmid'] !== null ? (int) $n['template_vmid'] : null,
                    'snapshot'      => (string) $n['snapshot'],
                    'console_user'  => $n['console_user'] !== null ? (string) $n['console_user'] : null,
                    'console_pass'  => (string) (Encryption::decrypt((string) ($n['console_pass_enc'] ?? '')) ?? ''),
                    'verify_ssl'    => (bool) $n['verify_ssl'],
                ];
            }
        }
        return null;
    }

    /** How many pooled VMs live on a server. */
    public static function vmCount(int $id): int
    {
        $r = Database::run('SELECT COUNT(*) AS n FROM exam_vm_pool WHERE pve_node_id = ?', [$id])->fetch();
        return (int) ($r['n'] ?? 0);
    }

    /** The pooled VMs registered on a server (vmid, label, assignment_id). */
    public static function poolVms(int $id): array
    {
        return Database::run(
            'SELECT p.vmid, p.label, p.assignment_id, a.state AS assignment_state
               FROM exam_vm_pool p LEFT JOIN exam_vm_assignments a ON a.id = p.assignment_id
              WHERE p.pve_node_id = ? ORDER BY p.label, p.vmid',
            [$id]
        )->fetchAll();
    }

    /** Remove a VM's registration (only if it is not currently in use). */
    public static function unregisterVm(int $id, int $vmid): array
    {
        $row = Database::run(
            'SELECT assignment_id FROM exam_vm_pool WHERE pve_node_id = ? AND vmid = ?', [$id, $vmid]
        )->fetch();
        if ($row === false) {
            return ['ok' => false, 'error' => 'That VM is not registered.'];
        }
        if ($row['assignment_id'] !== null) {
            return ['ok' => false, 'error' => 'That VM is in use right now; end the session first.'];
        }
        Database::run('DELETE FROM exam_vm_pool WHERE pve_node_id = ? AND vmid = ?', [$id, $vmid]);
        return ['ok' => true];
    }

    /** Per-label VM counts on a server: label => count. */
    public static function labelCounts(int $id): array
    {
        $rows = Database::run(
            'SELECT label, COUNT(*) AS n FROM exam_vm_pool WHERE pve_node_id = ? GROUP BY label ORDER BY label',
            [$id]
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) { $out[(string) $r['label']] = (int) $r['n']; }
        return $out;
    }

    /**
     * Known pool labels, label => human name. Free-form labels are allowed too.
     *
     * @return array<string,string>
     */
    public static function poolLabels(): array
    {
        return [
            'rocky-rhcsa' => 'Rocky Linux (RHCSA)',
            'win-2022'    => 'Windows Server 2022',
            'win11'       => 'Windows 11',
        ];
    }

    /** Distinct labels currently present in the pool (for allocation dropdowns). */
    public static function labelsInUse(): array
    {
        $rows = Database::run('SELECT DISTINCT label FROM exam_vm_pool ORDER BY label')->fetchAll();
        return array_map(static fn ($r) => (string) $r['label'], $rows);
    }

    /**
     * Register or relabel VMIDs on a server with a pool label. Idempotent.
     *
     * @param int[] $vmids
     * @return array{ok:bool,error?:string,added?:int,updated?:int}
     */
    public static function registerVms(int $nodeId, array $vmids, string $label): array
    {
        if (self::getNode($nodeId) === null) {
            return ['ok' => false, 'error' => 'No such server.'];
        }
        $label = trim($label) !== '' ? trim($label) : 'rocky-rhcsa';
        $added = 0; $updated = 0;
        foreach (array_unique(array_map('intval', $vmids)) as $vmid) {
            if ($vmid <= 0) {
                continue;
            }
            $exists = Database::run(
                'SELECT 1 FROM exam_vm_pool WHERE vmid = ? AND pve_node_id = ?', [$vmid, $nodeId]
            )->fetch();
            if ($exists === false) {
                Database::run('INSERT INTO exam_vm_pool (vmid, pve_node_id, label) VALUES (?, ?, ?)',
                    [$vmid, $nodeId, $label]);
                $added++;
            } else {
                Database::run('UPDATE exam_vm_pool SET label = ? WHERE vmid = ? AND pve_node_id = ?',
                    [$label, $vmid, $nodeId]);
                $updated++;
            }
        }
        return ['ok' => true, 'added' => $added, 'updated' => $updated];
    }

    /** Create or update a server from admin form input; blank secret fields keep the stored value. */
    public static function save(array $in): int
    {
        $inputError = self::brokerUrlError($in['broker_url'] ?? null) ?? self::inputError($in);
        if ($inputError !== null) {
            throw new \InvalidArgumentException($inputError);
        }
        $name     = trim((string) ($in['name'] ?? ''));
        $id       = (int) ($in['id'] ?? 0);
        $existing = $id > 0 ? self::getNode($id) : null;

        $keep = static function (string $field, ?string $input) use ($existing): ?string {
            $input = $input === null ? '' : trim($input);
            if ($input === '') {
                return $existing[$field] ?? null;
            }
            return Encryption::encrypt($input);
        };

        $f = [
            'name'             => $name,
            'broker_url'       => rtrim(trim((string) ($in['broker_url'] ?? '')), '/'),
            'broker_token_enc' => $keep('broker_token_enc', $in['broker_token'] ?? null),
            'tls_fingerprint'  => NodeTls::normalize((string) ($in['tls_fingerprint'] ?? '')) ?: null,
            'console_fingerprint' => NodeTls::normalize((string) ($in['console_fingerprint'] ?? '')) ?: null,
            'pve_host'         => trim((string) ($in['pve_host'] ?? '')) ?: null,
            'pve_node'         => trim((string) ($in['pve_node'] ?? '')) ?: null,
            'pve_token_enc'    => $keep('pve_token_enc', $in['pve_token'] ?? null),
            'pool'             => self::cleanPool($in['pool'] ?? null) ?: null,
            'template_vmid'    => ((int) ($in['template_vmid'] ?? 0)) ?: null,
            'snapshot'         => self::cleanSnapshot($in['snapshot'] ?? null),
            'console_user'     => trim((string) ($in['console_user'] ?? '')) ?: null,
            'console_pass_enc' => $keep('console_pass_enc', $in['console_pass'] ?? null),
            'verify_ssl'       => !empty($in['verify_ssl']) ? 1 : 0,
            'enabled'          => !empty($in['enabled']) ? 1 : 0,
        ];

        if ($existing) {
            Database::run(
                'UPDATE pve_nodes SET name=?, broker_url=?, broker_token_enc=?, tls_fingerprint=?, console_fingerprint=?, pve_host=?, pve_node=?,
                        pve_token_enc=?, pool=?, template_vmid=?, snapshot=?, console_user=?, console_pass_enc=?,
                        verify_ssl=?, enabled=? WHERE id=?',
                [$f['name'], $f['broker_url'], $f['broker_token_enc'], $f['tls_fingerprint'], $f['console_fingerprint'], $f['pve_host'],
                 $f['pve_node'], $f['pve_token_enc'], $f['pool'], $f['template_vmid'], $f['snapshot'],
                 $f['console_user'], $f['console_pass_enc'], $f['verify_ssl'], $f['enabled'], (int) $existing['id']]
            );
            return (int) $existing['id'];
        }
        Database::run(
            'INSERT INTO pve_nodes (name, broker_url, broker_token_enc, tls_fingerprint, console_fingerprint, pve_host, pve_node,
                    pve_token_enc, pool, template_vmid, snapshot, console_user, console_pass_enc, verify_ssl, enabled)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$f['name'], $f['broker_url'], $f['broker_token_enc'], $f['tls_fingerprint'], $f['console_fingerprint'], $f['pve_host'], $f['pve_node'],
             $f['pve_token_enc'], $f['pool'], $f['template_vmid'], $f['snapshot'], $f['console_user'],
             $f['console_pass_enc'], $f['verify_ssl'], $f['enabled']]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /**
     * Register every VM in the server's live Proxmox pool that is not pooled
     * yet. Never deletes.
     *
     * @return array{ok:bool,error?:string,added?:int,pool_total?:int,already?:int}
     */
    public static function syncPool(int $id, string $label = 'rocky-rhcsa'): array
    {
        $node = self::getNode($id);
        if ($node === null) {
            return ['ok' => false, 'error' => 'No such server.'];
        }
        $health = PveBrokerClient::health($node);
        if (!is_array($health) || empty($health['ok'])) {
            return ['ok' => false, 'error' => 'The server\'s broker did not respond.'];
        }
        $label = trim($label) !== '' ? trim($label) : 'rocky-rhcsa';
        $vmids = array_values(array_unique(array_map('intval', (array) ($health['pool_vmids'] ?? []))));
        $added = 0; $already = 0;
        foreach ($vmids as $vmid) {
            $row = Database::run(
                'SELECT 1 FROM exam_vm_pool WHERE vmid = ? AND pve_node_id = ?', [$vmid, $id]
            )->fetch();
            if ($row === false) {
                Database::run('INSERT INTO exam_vm_pool (vmid, pve_node_id, label) VALUES (?, ?, ?)',
                    [$vmid, $id, $label]);
                $added++;
            } else {
                $already++;   // never relabels an existing VM -- use "Register VMs" for that
            }
        }
        return ['ok' => true, 'added' => $added, 'already' => $already, 'pool_total' => count($vmids)];
    }

    /** Delete a server. Refuses while pooled VMs still reference it. */
    public static function delete(int $id): bool
    {
        if (self::vmCount($id) > 0) {
            return false;
        }
        Database::run('DELETE FROM pve_nodes WHERE id = ?', [$id]);
        return true;
    }
}
