<?php
/**
 * Database backup and restore in pure PHP/PDO (no mysqldump or tar binary;
 * shell exec is disabled).
 *
 * Two shapes: a plain .sql dump via dump()/restore(), and a portable .tar.gz
 * (database, persistent files, manifest) via dumpArchive()/unpackArchive().
 * DEFINER clauses are stripped. Restore is same-key: the manifest carries a
 * fingerprint of the encryption key so a restore can warn on a mismatch.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class BackupService
{
    private const BATCH_SIZE = 100;

    /** @var array<string,mixed> */
    private array $db;

    /** @param array<string,mixed> $dbConfig host/port/database/username/password/charset/socket */
    public function __construct(array $dbConfig)
    {
        $this->db = $dbConfig;
    }

    /** Build the service from the app's configured database settings. */
    public static function fromConfig(): self
    {
        return new self([
            'host'     => (string) Config::get('database.host', '127.0.0.1'),
            'port'     => (int) Config::get('database.port', 3306),
            'database' => (string) Config::get('database.database', 'lms'),
            'username' => (string) Config::get('database.username', ''),
            'password' => (string) Config::get('database.password', ''),
            'charset'  => (string) Config::get('database.charset', 'utf8mb4'),
            'socket'   => (string) Config::get('database.socket', ''),
        ]);
    }

    /**
     * Dump the database to a .sql file.
     *
     * @param ?callable $progress fn(string $phase, int $done, int $total, string $detail)
     */
    public function dump(string $filePath, ?callable $progress = null): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '-1');

        $pdo = $this->connect();
        $fp  = fopen($filePath, 'w');
        if (!$fp) {
            throw new \RuntimeException('Unable to open the backup file for writing.');
        }
        $dbName = (string) $this->db['database'];

        fwrite($fp, "-- LMS Platform database backup (PHP/PDO)\n");
        fwrite($fp, '-- Generated: ' . date('Y-m-d H:i:s') . "\n");
        fwrite($fp, '-- Database: ' . $dbName . "\n\n");
        fwrite($fp, "SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n");
        fwrite($fp, "SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        fwrite($fp, "SET NAMES utf8mb4;\n\n");

        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $tableCount = count($tables);
        $tableIdx   = 0;
        foreach ($tables as $table) {
            $tableIdx++;
            if ($progress) {
                $progress('dump', $tableIdx, $tableCount, (string) $table);
            }
            if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $table)) {
                continue;
            }
            $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(\PDO::FETCH_ASSOC);

            if (isset($create['Create View'])) {
                fwrite($fp, "--\n-- View `{$table}`\n--\n\n");
                fwrite($fp, "DROP VIEW IF EXISTS `{$table}`;\n");
                $ddl = preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`\s*/', '', (string) $create['Create View']);
                $ddl = preg_replace('/^CREATE\b/', 'CREATE OR REPLACE', (string) $ddl);
                fwrite($fp, $ddl . ";\n\n");
                continue;
            }
            $ddl = $create['Create Table'] ?? null;
            if ($ddl === null) {
                continue;
            }
            fwrite($fp, "--\n-- Table `{$table}`\n--\n\n");
            fwrite($fp, "DROP TABLE IF EXISTS `{$table}`;\n");
            fwrite($fp, $ddl . ";\n\n");

            $rowCount = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            if ($rowCount > 0) {
                fwrite($fp, "LOCK TABLES `{$table}` WRITE;\n");
                $stmt = $pdo->query("SELECT * FROM `{$table}`");
                $colList = null;
                $batch = [];
                while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                    if ($colList === null) {
                        $colList = '`' . implode('`, `', array_keys($row)) . '`';
                    }
                    $values = [];
                    foreach ($row as $val) {
                        $values[] = ($val === null) ? 'NULL' : $pdo->quote((string) $val);
                    }
                    $batch[] = '(' . implode(',', $values) . ')';
                    if (count($batch) >= self::BATCH_SIZE) {
                        fwrite($fp, "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    fwrite($fp, "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                fwrite($fp, "UNLOCK TABLES;\n\n");
            }
        }

        foreach (['PROCEDURE' => 'Create Procedure', 'FUNCTION' => 'Create Function'] as $type => $key) {
            $names = $pdo->query(
                'SELECT ROUTINE_NAME FROM INFORMATION_SCHEMA.ROUTINES WHERE ROUTINE_SCHEMA = '
                . $pdo->quote($dbName) . " AND ROUTINE_TYPE = '{$type}'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($names as $name) {
                fwrite($fp, "DROP {$type} IF EXISTS `{$name}`;\n");
                fwrite($fp, "DELIMITER ;;\n");
                $c = $pdo->query("SHOW CREATE {$type} `{$name}`")->fetch(\PDO::FETCH_ASSOC);
                if (!empty($c[$key])) {
                    fwrite($fp, preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`/', '', (string) $c[$key]) . " ;;\n");
                }
                fwrite($fp, "DELIMITER ;\n\n");
            }
        }

        foreach ($pdo->query('SHOW TRIGGERS')->fetchAll(\PDO::FETCH_ASSOC) as $trigger) {
            $name = $trigger['Trigger'];
            fwrite($fp, "DROP TRIGGER IF EXISTS `{$name}`;\n");
            fwrite($fp, "DELIMITER ;;\n");
            $c = $pdo->query("SHOW CREATE TRIGGER `{$name}`")->fetch(\PDO::FETCH_ASSOC);
            if (!empty($c['SQL Original Statement'])) {
                fwrite($fp, preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`/', '', (string) $c['SQL Original Statement']) . " ;;\n");
            }
            fwrite($fp, "DELIMITER ;\n\n");
        }

        fwrite($fp, "SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\n");
        fwrite($fp, "SET SQL_MODE=@OLD_SQL_MODE;\n");
        fclose($fp);
    }

    /**
     * Restore a .sql dump file, replacing the current schema and data.
     *
     * @param ?callable $progress fn(string $phase, int $done, int $total, string $detail)
     */
    public function restore(string $filePath, ?callable $progress = null): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '-1');

        $pdo = $this->connect();
        $sql = file_get_contents($filePath);
        if ($sql === false) {
            throw new \RuntimeException('Unable to read the backup file.');
        }

        $sql = preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`/', '', $sql);
        $sql = str_replace(['utf8mb4_0900_ai_ci', 'utf8mb4_0900_as_ci', 'utf8mb4_0900_as_cs'],
                           ['utf8mb4_unicode_ci', 'utf8mb4_unicode_ci', 'utf8mb4_bin'], (string) $sql);
        $sql = preg_replace('/DELIMITER\s+;;\s*\n?/', '', $sql);
        $sql = preg_replace('/DELIMITER\s+;\s*\n?/', '', (string) $sql);
        $sql = str_replace(' ;;', ';', (string) $sql);

        $statements = self::splitStatements($sql);
        $main = [];
        $views = [];
        foreach ($statements as $stmt) {
            if (preg_match('/^CREATE\s+(OR\s+REPLACE\s+)?(ALGORITHM\s*=\s*\S+\s+)?(SQL\s+SECURITY\s+\S+\s+)?VIEW\s+/i', ltrim($stmt))) {
                $views[] = $stmt;
            } else {
                $main[] = $stmt;
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $this->dropAllObjects($pdo);

        $ordered = array_merge($main, $views);
        $total   = count($ordered);
        $idx     = 0;
        $errors  = [];
        foreach ($ordered as $stmt) {
            $idx++;
            try {
                $pdo->exec($stmt);
            } catch (\PDOException $e) {
                $errors[] = $e->getMessage();
                error_log('Restore statement error: ' . $e->getMessage());
            }
            if ($progress && ($idx === $total || $idx % 25 === 0)) {
                $progress('restore', $idx, $total, '');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        if ($errors !== []) {
            throw new \RuntimeException(count($errors) . ' statement(s) failed during restore; see the error log.');
        }
    }

    /** Apply the idempotent sql_updates migrations after a restore. */
    public function applySqlUpdates(?callable $progress = null): int
    {
        $dir = dirname(__DIR__, 2) . '/sql_updates';
        if (!is_dir($dir)) {
            return 0;
        }
        $files = glob($dir . '/*.sql') ?: [];
        usort($files, 'strnatcasecmp');
        $total = count($files);
        $pdo = $this->connect();
        $count = 0;
        foreach ($files as $file) {
            $sql = (string) file_get_contents($file);
            if (trim($sql) !== '') {
                foreach (self::splitStatements($sql) as $stmt) {
                    try {
                        $pdo->exec($stmt);
                    } catch (\PDOException $e) {
                        if (!in_array($e->getCode(), ['42S21', '42000'], true)
                            && !preg_match('/Duplicate (column|key) name/i', $e->getMessage())) {
                            error_log('SQL update error (' . basename($file) . '): ' . $e->getMessage());
                        }
                    }
                }
            }
            $count++;
            if ($progress) {
                $progress('migrate', $count, $total, basename($file));
            }
        }
        return $count;
    }

    /** Non-reversible fingerprint of the encryption key, for portability checks. */
    public static function keyFingerprint(string $key): string
    {
        return $key === '' ? '' : substr(hash('sha256', 'lms-key|' . $key), 0, 16);
    }

    /**
     * Create a portable .tar.gz archive: the SQL dump, the given directories
     * and a manifest. Files are streamed in, not copied to a temp location.
     *
     * @param array<string,string> $fileDirs label => absolute directory path
     * @param ?string $keepSql also save the plain database dump to this path
     */
    public function dumpArchive(string $tgzPath, array $fileDirs, string $keyFingerprint, string $appVersion = '', ?callable $progress = null, ?string $keepSql = null): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '-1');
        ignore_user_abort(true);

        // Build in a hidden temp subdirectory so the listing glob never sees
        // the intermediates. PharData rejects a leading-dot archive name.
        $tmpDir = dirname($tgzPath) . '/.build_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true)) {
            throw new \RuntimeException('Could not create a temporary build directory.');
        }
        $sqlTmp = $tmpDir . '/database.sql';
        $tmpTar = $tmpDir . '/archive.tar';

        try {
            $this->dump($sqlTmp, $progress);
            $this->checkSql($sqlTmp);
            if ($keepSql !== null && !@copy($sqlTmp, $keepSql)) {
                throw new \RuntimeException('Could not save the database copy.');
            }

            // Count files first for a real percentage.
            $totalFiles = 0;
            foreach ($fileDirs as $label => $srcDir) {
                if (is_string($srcDir) && is_dir($srcDir) && preg_match('/^[a-z0-9_]+$/i', (string) $label)) {
                    $totalFiles += $this->countFiles($srcDir);
                }
            }
            $doneFiles = 0;
            $onFile = $progress ? function (string $label) use (&$doneFiles, $totalFiles, $progress): void {
                $doneFiles++;
                if ($doneFiles === $totalFiles || $doneFiles % 20 === 0) {
                    $progress('package', $doneFiles, max(1, $totalFiles), $label);
                }
            } : null;

            $included = [];
            $p = new \PharData($tmpTar);
            $p->addFile($sqlTmp, 'database.sql');
            foreach ($fileDirs as $label => $srcDir) {
                if (is_string($srcDir) && is_dir($srcDir) && preg_match('/^[a-z0-9_]+$/i', (string) $label)) {
                    $included[$label] = $this->addDirToPhar($p, $srcDir, 'files/' . $label, $onFile ? fn() => $onFile((string) $label) : null);
                }
            }
            if ($progress) {
                // compress() cannot report progress, so signal the start of
                // finalize and leave 100 to the finished request.
                $progress('finalize', 0, 1, 'Compressing archive');
            }
            $manifest = [
                'format'          => 'lms-full-backup',
                'version'         => 1,
                'created'         => date('Y-m-d H:i:s'),
                'database'        => (string) $this->db['database'],
                'key_fingerprint' => $keyFingerprint,
                'app_version'     => $appVersion,
                'includes'        => $included,
            ];
            $p->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $p->compress(\Phar::GZ);
            unset($p);

            if (!is_file($tmpTar . '.gz')) {
                throw new \RuntimeException('Archive compression failed.');
            }
            if (!@rename($tmpTar . '.gz', $tgzPath)) {
                throw new \RuntimeException('Could not finalize the archive file.');
            }
        } finally {
            $this->rrmdir($tmpDir);
        }
    }

    /**
     * Refuse a dump that is cut short or is not an LMS database, before
     * anything is dropped.
     */
    public function checkSql(string $filePath): void
    {
        $size = is_file($filePath) ? (int) filesize($filePath) : 0;
        $fp   = $size > 0 ? @fopen($filePath, 'rb') : false;
        if (!$fp) {
            throw new \RuntimeException('The database dump is empty or unreadable.');
        }
        $tables = 0;
        $users  = false;
        while (($line = fgets($fp)) !== false) {
            if (strncmp($line, 'CREATE TABLE', 12) === 0) {
                $tables++;
                $users = $users || preg_match('/^CREATE TABLE (IF NOT EXISTS )?`users`/', $line) === 1;
            }
        }
        fseek($fp, max(0, $size - 4096));
        $tail = (string) stream_get_contents($fp);
        fclose($fp);

        // Every complete dump ends by restoring session settings or with a completion note.
        if (!preg_match('/(@OLD_[A-Z_]+\s*(\*\/)?\s*;|-- Dump completed[^\n]*)\s*$/', $tail)) {
            throw new \RuntimeException('The database dump is cut short: it does not end the way a complete dump does.');
        }
        if ($tables === 0 || !$users) {
            throw new \RuntimeException('The database dump does not hold an LMS database (no users table).');
        }
    }

    /** Refuse an archive that cannot be read to its end or lacks its parts. */
    public function checkArchive(string $tgzPath): void
    {
        if (!is_file($tgzPath) || filesize($tgzPath) === 0) {
            throw new \RuntimeException('The archive is empty.');
        }
        try {
            // The manifest is written last, so finding it proves the archive is whole.
            $arch = new \PharData($tgzPath);
            $ok   = isset($arch['database.sql']) && isset($arch['manifest.json']);
            unset($arch);
        } catch (\Throwable $e) {
            error_log('Archive check failed: ' . $e->getMessage());
            $ok = false;
        }
        if (!$ok) {
            throw new \RuntimeException('The archive is damaged or incomplete.');
        }
    }

    /**
     * Extract a .tar.gz archive from dumpArchive() into a temporary folder
     * and check its database dump. Nothing live is touched.
     *
     * @return string the temporary folder; pass it to discardUnpacked() when done
     */
    public function unpackArchive(string $tgzPath, ?callable $progress = null): string
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '-1');
        ignore_user_abort(true);

        $tmp = dirname($tgzPath) . '/.restore_' . bin2hex(random_bytes(6));
        if (!@mkdir($tmp, 0700, true)) {
            throw new \RuntimeException('Could not create a temporary restore directory.');
        }
        try {
            if ($progress) {
                $progress('extract', 0, 1, 'Extracting archive');
            }
            try {
                $arch = new \PharData($tgzPath);
                $arch->extractTo($tmp, null, true);
                unset($arch);
            } catch (\Throwable $e) {
                error_log('Archive extract failed: ' . $e->getMessage());
                throw new \RuntimeException('The archive is damaged or incomplete.');
            }
            if (!is_file($tmp . '/database.sql')) {
                throw new \RuntimeException('The archive does not contain a database.sql file.');
            }
            $this->checkSql($tmp . '/database.sql');
            if ($progress) {
                $progress('extract', 1, 1, 'Extracting archive');
            }
        } catch (\Throwable $e) {
            $this->rrmdir($tmp);
            throw $e;
        }
        return $tmp;
    }

    /** The manifest of an unpacked archive, or null when it has none. */
    public function unpackedManifest(string $tmp): ?array
    {
        $decoded = is_file($tmp . '/manifest.json')
            ? json_decode((string) file_get_contents($tmp . '/manifest.json'), true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Merge the files of an unpacked archive back (archived files win; others
     * are left untouched).
     *
     * @param array<string,string> $fileDirs label => absolute target directory
     * @return array<string,int> label => files restored
     */
    public function restoreUnpackedFiles(string $tmp, array $fileDirs, ?callable $progress = null): array
    {
        $totalFiles = 0;
        foreach ($fileDirs as $label => $dstDir) {
            $src = $tmp . '/files/' . $label;
            if (is_string($dstDir) && is_dir($src)) {
                $totalFiles += $this->countFiles($src);
            }
        }
        $doneFiles = 0;
        $onFile = $progress ? function () use (&$doneFiles, $totalFiles, $progress): void {
            $doneFiles++;
            if ($doneFiles === $totalFiles || $doneFiles % 20 === 0) {
                $progress('restore_files', $doneFiles, max(1, $totalFiles), 'Restoring files');
            }
        } : null;

        $restored = [];
        foreach ($fileDirs as $label => $dstDir) {
            $src = $tmp . '/files/' . $label;
            if (is_string($dstDir) && is_dir($src)) {
                if (!is_dir($dstDir)) {
                    @mkdir($dstDir, 0755, true);
                }
                $restored[$label] = $this->copyDirInto($src, $dstDir, $onFile);
            }
        }
        return $restored;
    }

    /** Remove a folder made by unpackArchive(). */
    public function discardUnpacked(string $tmp): void
    {
        if (preg_match('#/\.restore_[a-f0-9]{12}$#', $tmp) === 1) {
            $this->rrmdir($tmp);
        }
    }

    /** Bytes used by the files under the given directories. */
    public function dirBytes(array $dirs): int
    {
        $bytes = 0;
        foreach ($dirs as $dir) {
            if (!is_string($dir) || !is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $item) {
                if ($item->isFile()) {
                    $bytes += (int) $item->getSize();
                }
            }
        }
        return $bytes;
    }

    /** Count the files (not directories) under $dir, recursively. */
    private function countFiles(string $dir): int
    {
        $n = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            if ($item->isFile()) {
                $n++;
            }
        }
        return $n;
    }

    /** Add every file under $dir into the archive beneath $prefix. Returns file count. */
    private function addDirToPhar(\PharData $p, string $dir, string $prefix, ?callable $onFile = null): int
    {
        $count = 0;
        $base  = rtrim($dir, '/');
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($base))), '/');
            if ($rel === '') {
                continue;
            }
            $local = $prefix . '/' . $rel;
            if ($item->isDir()) {
                $p->addEmptyDir($local);
            } elseif ($item->isFile()) {
                $p->addFile($item->getPathname(), $local);
                $count++;
                if ($onFile) {
                    $onFile();
                }
            }
        }
        return $count;
    }

    /** Copy every file under $srcDir into $dstDir, overwriting. Returns file count. */
    private function copyDirInto(string $srcDir, string $dstDir, ?callable $onFile = null): int
    {
        $count = 0;
        $base  = rtrim($srcDir, '/');
        $dst   = rtrim($dstDir, '/');
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($base))), '/');
            if ($rel === '') {
                continue;
            }
            $target = $dst . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($target)) {
                    @mkdir($target, 0755, true);
                }
            } elseif ($item->isFile()) {
                @copy($item->getPathname(), $target);
                $count++;
                if ($onFile) {
                    $onFile();
                }
            }
        }
        return $count;
    }

    /** Recursively remove a directory and its contents. */
    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function dropAllObjects(\PDO $pdo): void
    {
        $dbName = (string) $this->db['database'];
        foreach ($pdo->query('SHOW TRIGGERS')->fetchAll(\PDO::FETCH_ASSOC) as $t) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', (string) $t['Trigger'])) {
                $pdo->exec("DROP TRIGGER IF EXISTS `{$t['Trigger']}`");
            }
        }
        $views = $pdo->query('SELECT TABLE_NAME FROM INFORMATION_SCHEMA.VIEWS WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($views as $v) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', (string) $v)) {
                $pdo->exec("DROP VIEW IF EXISTS `{$v}`");
            }
        }
        foreach (['PROCEDURE', 'FUNCTION'] as $type) {
            $names = $pdo->query('SELECT ROUTINE_NAME FROM INFORMATION_SCHEMA.ROUTINES WHERE ROUTINE_SCHEMA = ' . $pdo->quote($dbName) . " AND ROUTINE_TYPE = '{$type}'")->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($names as $n) {
                if (preg_match('/^[a-zA-Z0-9_]+$/', (string) $n)) {
                    $pdo->exec("DROP {$type} IF EXISTS `{$n}`");
                }
            }
        }
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', (string) $tbl)) {
                $pdo->exec("DROP TABLE IF EXISTS `{$tbl}`");
            }
        }
    }

    /**
     * Split SQL into statements, respecting quoted strings and comments.
     *
     * @return string[]
     */
    private static function splitStatements(string $sql): array
    {
        $out = [];
        $cur = '';
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $i += 2;
                while ($i < $len && !($sql[$i] === '*' && $i + 1 < $len && $sql[$i + 1] === '/')) { $i++; }
                $i += 2;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $cur .= $ch;
                $i++;
                while ($i < $len) {
                    $cur .= $sql[$i];
                    if ($sql[$i] === '\\') {
                        $i++;
                        if ($i < $len) { $cur .= $sql[$i]; }
                    } elseif ($sql[$i] === $quote) {
                        break;
                    }
                    $i++;
                }
                $i++;
                continue;
            }
            if ($ch === ';') {
                $t = trim($cur);
                if ($t !== '') { $out[] = $t; }
                $cur = '';
                $i++;
                continue;
            }
            $cur .= $ch;
            $i++;
        }
        $t = trim($cur);
        if ($t !== '') { $out[] = $t; }
        return $out;
    }

    private function connect(): \PDO
    {
        $socket = (string) ($this->db['socket'] ?? '');
        if ($socket !== '') {
            $dsn = "mysql:unix_socket={$socket};dbname={$this->db['database']};charset={$this->db['charset']}";
        } else {
            $dsn = "mysql:host={$this->db['host']};port={$this->db['port']};dbname={$this->db['database']};charset={$this->db['charset']}";
        }
        return new \PDO($dsn, (string) $this->db['username'], (string) $this->db['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
