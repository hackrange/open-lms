<?php
/**
 * Branding asset management (logo, footer logo, favicon).
 *
 * Author: Tim Rice
 *
 * Assets live on the persistent volume, outside the web root, and are served
 * through branding.php.
 */

declare(strict_types=1);

namespace Lms;

final class Branding
{
    private const MAX_BYTES = 2_097_152; // 2 MB

    /**
     * asset key => [stored filename, config flag key or null, allowed mimes]
     *
     * @return array<string, array{file: string, config: ?string, mimes: string[]}>
     */
    public static function assets(): array
    {
        return [
            'logo' => [
                'file'   => 'logo.png',
                'config' => 'logo_url',
                'mimes'  => ['image/png', 'image/jpeg', 'image/gif', 'image/webp'],
            ],
            'footer_logo' => [
                'file'   => 'footer-logo.png',
                'config' => 'footer_logo_url',
                'mimes'  => ['image/png', 'image/jpeg', 'image/gif', 'image/webp'],
            ],
            'favicon' => [
                'file'   => 'favicon.ico',
                'config' => null,
                'mimes'  => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/png'],
            ],
        ];
    }

    private static function dir(): string
    {
        return rtrim((string) Config::get('app.branding_path', '/persistent/branding'), '/');
    }

    public static function path(string $key): ?string
    {
        $assets = self::assets();
        if (!isset($assets[$key])) {
            return null;
        }
        $path = self::dir() . '/' . $assets[$key]['file'];
        return is_file($path) ? $path : null;
    }

    /**
     * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int} $file
     * @return array{status: string, message: string}
     */
    public static function handleUpload(string $key, array $file): array
    {
        $assets = self::assets();
        if (!isset($assets[$key])) {
            return ['status' => 'error', 'message' => 'Unknown branding asset.'];
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['status' => 'error', 'message' => 'No file was uploaded.'];
        }
        if (($file['size'] ?? 0) > self::MAX_BYTES) {
            return ['status' => 'error', 'message' => 'File is too large (2 MB maximum).'];
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp)) {
            return ['status' => 'error', 'message' => 'Invalid upload.'];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($tmp);
        if (!in_array($mime, $assets[$key]['mimes'], true)) {
            return ['status' => 'error', 'message' => 'Unsupported file type.'];
        }

        $dir  = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $dest = $dir . '/' . $assets[$key]['file'];

        // Keep the shipped default so reset() can restore it.
        if (is_file($dest) && !is_file($dest . '.default')) {
            @copy($dest, $dest . '.default');
        }

        if (!move_uploaded_file($tmp, $dest)) {
            return ['status' => 'error', 'message' => 'Could not save the file.'];
        }
        @chmod($dest, 0644);

        if ($assets[$key]['config'] !== null) {
            Settings::set($assets[$key]['config'], $assets[$key]['file']);
        }
        AuditLog::record('branding_upload', currentUser()['id'] ?? null, 'branding', null, $key);
        return ['status' => 'ok', 'message' => 'Uploaded.'];
    }

    public static function reset(string $key): void
    {
        $assets = self::assets();
        if (!isset($assets[$key])) {
            return;
        }
        $dest = self::dir() . '/' . $assets[$key]['file'];
        if (is_file($dest . '.default')) {
            @copy($dest . '.default', $dest);
        } else {
            @unlink($dest);
        }
        if ($assets[$key]['config'] !== null) {
            Settings::set($assets[$key]['config'], '');
        }
    }

    /** Stream an asset. Public: the login page uses it. */
    public static function serve(string $key): void
    {
        $path = self::path($key);
        if ($path === null) {
            http_response_code(404);
            exit;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($path);

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }
}
