<?php
/**
 * Database access (PDO singleton).
 *
 * Author: Tim Rice
 *
 * Prepared statements only. Never build SQL from user input.
 */

declare(strict_types=1);

namespace Lms;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $host    = (string) Config::get('database.host', '127.0.0.1');
        $port    = (int) Config::get('database.port', 3306);
        $name    = (string) Config::get('database.database', 'lms');
        $charset = (string) Config::get('database.charset', 'utf8mb4');
        $socket  = (string) Config::get('database.socket', '');

        if ($socket !== '') {
            $dsn = "mysql:unix_socket={$socket};dbname={$name};charset={$charset}";
        } else {
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
        }

        self::$pdo = new PDO(
            $dsn,
            (string) Config::get('database.username', ''),
            (string) Config::get('database.password', ''),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );

        // Stored datetimes are UTC; pin the connection so NOW() is too.
        self::$pdo->exec("SET time_zone = '+00:00'");

        return self::$pdo;
    }

    /**
     * Epoch seconds for a datetime column, parsed as UTC. Never use strtotime()
     * on a stored datetime: it parses in PHP's default (display) timezone.
     */
    public static function epoch(?string $utcDatetime): ?int
    {
        if ($utcDatetime === null || trim($utcDatetime) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($utcDatetime, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Take a named, server-wide lock, waiting up to $wait seconds. False if it
     * is still held. Released by unlock() or when the request ends.
     */
    public static function lock(string $name, int $wait = 0): bool
    {
        return (int) self::run('SELECT GET_LOCK(?, ?)', [substr($name, 0, 64), $wait])->fetchColumn() === 1;
    }

    public static function unlock(string $name): void
    {
        self::run('SELECT RELEASE_LOCK(?)', [substr($name, 0, 64)]);
    }

    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
}
