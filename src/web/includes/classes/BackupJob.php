<?php
/**
 * Backups and restores as background jobs. The Backup page records a small
 * job file and returns; a cron worker does the work and writes progress to
 * a status file that the page polls.
 *
 * Files, all in the backup folder and readable only by the web account:
 *   .job_<token>.json       a request waiting for the worker
 *   .running_<token>.json   the request the worker is on
 *   .progress_<token>.json  {state, percent, phase, detail} for the page
 *   .last_result.json       outcome of the last job, shown once on the page
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class BackupJob
{
    private const KINDS = ['create', 'create_full', 'restore'];
    private const NAME  = '/^lms_(backup|full|upload|prerestore)_\d{4}-\d{2}-\d{2}_\d{6}\.(sql|tar\.gz)$/';
    private const BANDS = [
        'create'       => ['dump' => [0, 100]],
        'create_full'  => ['dump' => [0, 40], 'package' => [40, 90], 'finalize' => [90, 99]],
        'restore_sql'  => ['check' => [0, 3], 'snapshot' => [3, 15], 'restore' => [15, 92], 'migrate' => [92, 100], 'rollback' => [92, 99]],
        'restore_full' => ['check' => [0, 2], 'extract' => [2, 12], 'snapshot' => [12, 30], 'verify' => [30, 35], 'restore' => [35, 80],
                           'migrate' => [80, 86], 'restore_files' => [86, 100], 'rollback' => [86, 99]],
    ];

    public static function dir(): string
    {
        $dir = rtrim((string) Config::get('app.backup_path', '/persistent/backups'), '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /** Progress tokens come from the browser: plain hex only. */
    public static function validToken(string $t): bool
    {
        return preg_match('/^[a-f0-9]{8,64}$/', $t) === 1;
    }

    /** A backup file name is safe only if it matches the strict pattern. */
    public static function validName(string $name): bool
    {
        return $name === basename($name) && preg_match(self::NAME, $name) === 1;
    }

    public static function progressFile(string $token): string
    {
        return self::dir() . '/.progress_' . $token . '.json';
    }

    /** The token of the job that is waiting or running, or '' when idle. */
    public static function activeToken(): string
    {
        $files = array_merge(glob(self::dir() . '/.running_*.json') ?: [], glob(self::dir() . '/.job_*.json') ?: []);
        foreach ($files as $f) {
            if (preg_match('/_([a-f0-9]{8,64})\.json$/', $f, $m) === 1) {
                return $m[1];
            }
        }
        return '';
    }

    /**
     * Record a request for the worker. One job at a time: a restore must never
     * start while a backup is still being written.
     *
     * @return array{status:string, message:string, token:string}
     */
    public static function queue(string $kind, string $file, int $userId, string $token): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return ['status' => 'error', 'message' => 'Unknown backup action.', 'token' => ''];
        }
        if ($kind === 'restore' && (!self::validName($file) || !is_file(self::dir() . '/' . $file))) {
            return ['status' => 'error', 'message' => 'That backup was not found.', 'token' => ''];
        }
        if (self::activeToken() !== '') {
            return ['status' => 'error', 'message' => 'A backup or restore is already running. Wait for it to finish.', 'token' => self::activeToken()];
        }
        if (!self::validToken($token)) {
            $token = bin2hex(random_bytes(16));
        }
        self::writeStatus($token, 'queued', 0, 'queued', '');
        $job  = ['kind' => $kind, 'file' => $kind === 'restore' ? $file : '', 'user_id' => $userId, 'token' => $token, 'queued_at' => time()];
        $path = self::dir() . '/.job_' . $token . '.json';
        if (@file_put_contents($path, (string) json_encode($job), LOCK_EX) === false) {
            return ['status' => 'error', 'message' => 'Could not record the request. Check that the backup folder is writable.', 'token' => ''];
        }
        @chmod($path, 0600);
        return ['status' => 'queued', 'message' => 'Started in the background.', 'token' => $token];
    }

    /** Take and clear the outcome of the last finished job (shown once). */
    public static function takeLastResult(): ?array
    {
        $path = self::dir() . '/.last_result.json';
        if (!is_file($path)) {
            return null;
        }
        $res = json_decode((string) @file_get_contents($path), true);
        @unlink($path);
        return is_array($res) ? $res : null;
    }

    /**
     * Run every waiting job, oldest first. The cron worker holds a lock, so a
     * "running" file found at the start is from a dead worker and is failed.
     */
    public static function work(): void
    {
        $dir = self::dir();
        foreach (glob($dir . '/.running_*.json') ?: [] as $stale) {
            $job = json_decode((string) @file_get_contents($stale), true);
            @unlink($stale);
            if (is_array($job) && self::validToken((string) ($job['token'] ?? ''))) {
                self::finish($job, false, 'The job was interrupted before it finished (the server may have restarted). Please run it again.');
            }
        }
        $jobs = glob($dir . '/.job_*.json') ?: [];
        usort($jobs, static fn ($a, $b) => (int) filemtime($a) <=> (int) filemtime($b));
        foreach ($jobs as $path) {
            $job = json_decode((string) @file_get_contents($path), true);
            $running = str_replace('/.job_', '/.running_', $path);
            if (!is_array($job) || !self::validToken((string) ($job['token'] ?? '')) || !@rename($path, $running)) {
                @unlink($path);
                continue;
            }
            try {
                $message = self::run($job);
                self::finish($job, true, $message);
            } catch (\Throwable $e) {
                error_log('Backup job failed: ' . $e->getMessage());
                self::finish($job, false, ((string) $job['kind'] === 'restore' ? 'Restore failed: ' : 'Backup failed: ') . Security::publicError($e));
            }
            @unlink($running);
        }
    }

    /** Do one job and return the message for the administrator. */
    private static function run(array $job): string
    {
        @set_time_limit(0);
        $dir   = self::dir();
        $kind  = (string) $job['kind'];
        $uid   = (int) ($job['user_id'] ?? 0);
        $token = (string) $job['token'];
        $stamp = date('Y-m-d_His');
        $svc   = BackupService::fromConfig();
        $keyFp = BackupService::keyFingerprint((string) Config::get('encryption.key', ''));
        $fileDirs = [
            'images'   => rtrim((string) Config::get('app.media_path', '/persistent/images'), '/'),
            'branding' => rtrim((string) Config::get('app.branding_path', '/persistent/branding'), '/'),
        ];
        $size = static fn (string $f): string => round(filesize($f) / 1048576, 2) . ' MB';

        if ($kind === 'create' || $kind === 'create_full') {
            $full = $kind === 'create_full';
            $file = $dir . ($full ? '/lms_full_' . $stamp . '.tar.gz' : '/lms_backup_' . $stamp . '.sql');
            if ($full) {
                $svc->dumpArchive($file, $fileDirs, $keyFp, '', self::progress($token, 'create_full'));
            } else {
                $svc->dump($file, self::progress($token, 'create'));
            }
            if (!is_file($file) || filesize($file) === 0) {
                @unlink($file);
                throw new \RuntimeException('The backup file was empty.');
            }
            @chmod($file, 0600);
            AuditLog::record('backup_create', $uid, 'backup', null, basename($file));
            return ($full ? 'Full backup created: ' : 'Backup created: ') . basename($file) . ' (' . $size($file) . ')'
                . ($full ? ', including media and branding files.' : '.');
        }

        $name = (string) ($job['file'] ?? '');
        if (!self::validName($name) || !is_file($dir . '/' . $name)) {
            throw new \RuntimeException('That backup was not found.');
        }
        $target  = $dir . '/' . $name;
        $archive = substr($name, -7) === '.tar.gz';
        $prog    = self::progress($token, $archive ? 'restore_full' : 'restore_sql');

        // Nothing live changes until the chosen backup and a snapshot of the
        // current state have both passed their checks.
        $prog('check', 0, 1, 'Checking the backup');
        $need = (int) filesize($target) * 2 + ($archive ? $svc->dirBytes($fileDirs) : 0) + 268435456;
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $need) {
            throw new \RuntimeException('Not enough free disk space for a safe restore: about '
                . round($need / 1073741824, 1) . ' GB needed, ' . round($free / 1073741824, 1) . ' GB free. Nothing was changed.');
        }
        $pre      = $dir . '/lms_prerestore_' . $stamp . ($archive ? '.tar.gz' : '.sql');
        $undoSql  = $archive ? $dir . '/.undo_' . $token . '.sql' : $pre;
        $unpacked = null;
        try {
            if ($archive) {
                $unpacked = $svc->unpackArchive($target, $prog);
                $sqlFile  = $unpacked . '/database.sql';
            } else {
                $svc->checkSql($target);
                $sqlFile = $target;
            }

            $prog('snapshot', 0, 1, 'Creating safety snapshot');
            if ($archive) {
                $svc->dumpArchive($pre, $fileDirs, $keyFp, '', null, $undoSql);
                @chmod($undoSql, 0600);
                $prog('verify', 0, 1, 'Checking the safety snapshot');
                $svc->checkArchive($pre);
            } else {
                $svc->dump($pre);
                $svc->checkSql($pre);
            }
            @chmod($pre, 0600);
            $prog('snapshot', 1, 1, 'Safety snapshot saved');
        } catch (\Throwable $e) {
            if ($unpacked !== null) {
                $svc->discardUnpacked($unpacked);
            }
            if ($archive) {
                @unlink($undoSql);
            }
            @unlink($pre);
            throw new \RuntimeException('Nothing was changed. ' . Security::publicError($e));
        }

        try {
            try {
                $svc->restore($sqlFile, $prog);
            } catch (\Throwable $e) {
                error_log('Restore failed, putting the snapshot back: ' . $e->getMessage());
                $prog('rollback', 0, 1, 'Putting the previous data back');
                try {
                    $svc->restore($undoSql);
                } catch (\Throwable $e2) {
                    error_log('Snapshot could not be put back: ' . $e2->getMessage());
                    throw new \RuntimeException('The database restore failed and the previous data could not be put back automatically.'
                        . ' Restore the snapshot ' . basename($pre) . ' to recover.');
                }
                throw new \RuntimeException('The database in ' . $name . ' could not be loaded (' . Security::publicError($e)
                    . '). The previous data was put back; nothing was changed.');
            }
            $applied = $svc->applySqlUpdates($prog);

            if ($archive) {
                $parts = [];
                foreach ($svc->restoreUnpackedFiles((string) $unpacked, $fileDirs, $prog) as $label => $count) {
                    $parts[] = $count . ' ' . $label;
                }
                $fileMsg = $parts !== [] ? ' Files restored: ' . implode(', ', $parts) . '.' : '';
                $mf      = $svc->unpackedManifest((string) $unpacked);
                $keyMsg  = (is_array($mf) && !empty($mf['key_fingerprint']) && $mf['key_fingerprint'] !== $keyFp)
                    ? ' WARNING: this backup was made on an instance with a different encryption key, so encrypted secrets'
                      . ' (TOTP seeds, SAML and SCIM keys) will not decrypt until this instance is configured with the source'
                      . ' encryption key. Local password logins are unaffected.'
                    : '';
                $summary = 'Full restore complete from ' . $name . ' (' . $applied . ' migration file(s) re-applied).' . $fileMsg
                    . ' A pre-restore snapshot was saved as ' . basename($pre) . '.' . $keyMsg;
            } else {
                $summary = 'Restore complete from ' . $name . ' (' . $applied . ' migration file(s) re-applied).'
                    . ' A pre-restore snapshot was saved as ' . basename($pre) . '.';
            }
        } finally {
            if ($unpacked !== null) {
                $svc->discardUnpacked($unpacked);
            }
            if ($archive) {
                @unlink($undoSql);
            }
        }
        AuditLog::record('backup_restore', $uid, 'backup', null, $name);
        return $summary;
    }

    /** Record the outcome for the page, and mark the status file as final. */
    private static function finish(array $job, bool $ok, string $message): void
    {
        $token = (string) $job['token'];
        self::writeStatus($token, $ok ? 'done' : 'error', $ok ? 100 : 0, $ok ? 'done' : 'error', '');
        $path = self::dir() . '/.last_result.json';
        @file_put_contents($path, (string) json_encode(['ok' => $ok, 'message' => $message, 'at' => time()]), LOCK_EX);
        @chmod($path, 0600);
    }

    private static function writeStatus(string $token, string $state, int $percent, string $phase, string $detail): void
    {
        $pf = self::progressFile($token);
        @file_put_contents($pf, (string) json_encode([
            'state' => $state, 'percent' => $percent, 'phase' => $phase, 'detail' => $detail,
        ]), LOCK_EX);
        @chmod($pf, 0600);
    }

    /**
     * A progress callback for BackupService: each step maps to a band of the
     * overall percentage, and writes are throttled.
     */
    private static function progress(string $token, string $kind): callable
    {
        $bands = self::BANDS[$kind] ?? ['dump' => [0, 100]];
        $last  = ['p' => -1, 't' => 0.0];
        return static function (string $phase, int $done, int $total, string $detail) use ($token, $bands, &$last): void {
            [$start, $end] = $bands[$phase] ?? [0, 100];
            $ratio = $total > 0 ? min(1.0, max(0.0, $done / $total)) : 1.0;
            $pct   = (int) round($start + ($end - $start) * $ratio);
            $now   = microtime(true);
            if ($pct === $last['p'] && ($now - $last['t']) < 0.25) {
                return;
            }
            $last = ['p' => $pct, 't' => $now];
            self::writeStatus($token, 'running', $pct, $phase, $detail);
        };
    }
}
