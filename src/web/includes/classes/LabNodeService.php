<?php
/**
 * Lab nodes: the pool of servers that run disposable lab containers.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class LabNodeService
{
    /** @return array<int, array> */
    public static function listNodes(): array
    {
        return Database::run('SELECT * FROM lab_nodes ORDER BY name')->fetchAll();
    }

    public static function getNode(int $id): ?array
    {
        $r = Database::run('SELECT * FROM lab_nodes WHERE id = ?', [$id])->fetch();
        return $r ?: null;
    }

    public static function getByName(string $name): ?array
    {
        $r = Database::run('SELECT * FROM lab_nodes WHERE name = ?', [$name])->fetch();
        return $r ?: null;
    }

    /** @return array<int, array> */
    public static function enabledNodes(): array
    {
        return Database::run('SELECT * FROM lab_nodes WHERE enabled = 1 ORDER BY name')->fetchAll();
    }

    /**
     * Pick the healthy enabled node with a free slot and the most headroom
     * (free RAM, discounted by CPU load). Null if none is reachable or all are full.
     */
    public static function pickNode(): ?array
    {
        $best = null;
        $bestScore = -INF;
        self::$pickFault = 'none';
        foreach (self::enabledNodes() as $node) {
            $health = BrokerClient::health($node);
            if ($health === null || empty($health['ok'])) {
                if (self::$pickFault === 'none') {
                    self::$pickFault = 'unreachable';
                }
                continue;
            }
            self::$pickFault = 'full';
            $cap  = (int) ($health['capacity'] ?? 0);
            $run  = (int) ($health['running'] ?? 0);
            $free = min($cap - $run, (int) $node['capacity'] - $run);
            if ($free <= 0) {
                continue; // respect the count-based capacity cap
            }
            $memFree = (int) ($health['memAvailableMb'] ?? 0);
            if ($memFree > 0) {
                $cpus = max(1, (int) ($health['cpus'] ?? 1));
                $loadPerCore = (float) ($health['load1'] ?? 0) / $cpus;
                $score = $memFree * max(0.1, 1.0 - min(1.0, $loadPerCore));
            } else {
                $score = $free * 100000; // legacy broker: no resource metrics
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $node;
            }
        }
        if ($best !== null) {
            self::$pickFault = '';
        }
        return $best;
    }

    /** Why the latest pickNode() found nothing: none, unreachable or full. */
    private static string $pickFault = '';

    public static function pickFault(): string
    {
        return self::$pickFault;
    }

    /** Create or update a node. A blank secret keeps the stored value. */
    public static function save(array $in): int
    {
        $name = trim((string) ($in['name'] ?? ''));
        // By id when given, otherwise upsert by name.
        $id = (int) ($in['id'] ?? 0);
        $existing = $id > 0 ? self::getNode($id) : ($name !== '' ? self::getByName($name) : null);

        $keep = static function (string $field, ?string $input) use ($existing): ?string {
            $input = $input === null ? '' : trim($input);
            if ($input === '') {
                return $existing[$field] ?? null;   // keep stored
            }
            return Encryption::encrypt($input);
        };

        $fields = [
            'name'              => $name,
            'mode'              => in_array($in['mode'] ?? 'local', ['local', 'remote'], true) ? $in['mode'] : 'local',
            'broker_url'        => trim((string) ($in['broker_url'] ?? '')),
            'broker_secret_enc' => $keep('broker_secret_enc', $in['broker_secret'] ?? null),
            'broker_user'       => trim((string) ($in['broker_user'] ?? '')) ?: null,
            'broker_pass_enc'   => $keep('broker_pass_enc', $in['broker_pass'] ?? null),
            'broker_totp_enc'   => $keep('broker_totp_enc', $in['broker_totp'] ?? null),
            'guac_base_url'     => trim((string) ($in['guac_base_url'] ?? '')),
            'guac_api_url'      => trim((string) ($in['guac_api_url'] ?? '')) ?: null,
            'tls_fingerprint'   => NodeTls::normalize((string) ($in['tls_fingerprint'] ?? '')) ?: null,
            'json_secret_enc'   => $keep('json_secret_enc', $in['json_secret'] ?? null),
            'capacity'          => max(1, (int) ($in['capacity'] ?? 10)),
            'enabled'           => !empty($in['enabled']) ? 1 : 0,
        ];

        if ($existing) {
            Database::run(
                'UPDATE lab_nodes SET mode=?, broker_url=?, broker_secret_enc=?, broker_user=?, broker_pass_enc=?,
                        broker_totp_enc=?, guac_base_url=?, guac_api_url=?, tls_fingerprint=?, json_secret_enc=?,
                        capacity=?, enabled=? WHERE id=?',
                [
                    $fields['mode'], $fields['broker_url'], $fields['broker_secret_enc'], $fields['broker_user'],
                    $fields['broker_pass_enc'], $fields['broker_totp_enc'], $fields['guac_base_url'],
                    $fields['guac_api_url'], $fields['tls_fingerprint'], $fields['json_secret_enc'],
                    $fields['capacity'], $fields['enabled'], (int) $existing['id'],
                ]
            );
            return (int) $existing['id'];
        }

        Database::run(
            'INSERT INTO lab_nodes (name, mode, broker_url, broker_secret_enc, broker_user, broker_pass_enc,
                    broker_totp_enc, guac_base_url, guac_api_url, tls_fingerprint, json_secret_enc, capacity, enabled)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $fields['name'], $fields['mode'], $fields['broker_url'], $fields['broker_secret_enc'],
                $fields['broker_user'], $fields['broker_pass_enc'], $fields['broker_totp_enc'],
                $fields['guac_base_url'], $fields['guac_api_url'], $fields['tls_fingerprint'],
                $fields['json_secret_enc'], $fields['capacity'], $fields['enabled'],
            ]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /**
     * A disabled node gets no new labs; running ones keep working and are
     * torn down normally. Returns false when the id matches no node.
     */
    public static function setEnabled(int $id, bool $enabled): bool
    {
        if (self::getNode($id) === null) {
            return false;
        }
        Database::run('UPDATE lab_nodes SET enabled = ? WHERE id = ?', [$enabled ? 1 : 0, $id]);
        return true;
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM lab_nodes WHERE id = ?', [$id]);
    }
}
