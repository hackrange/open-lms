<?php
/**
 * Course completion and certificates.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

use Dompdf\Dompdf;
use Dompdf\Options;

final class CertificateService
{
    /** Public certificate validation page from settings; '' when unset or not https. */
    public static function publicBase(): string
    {
        $url = trim((string) Settings::get('certificate.public_url', ''));
        return preg_match('#^https://[^\s/]+#i', $url) === 1 ? $url : '';
    }

    public static function hasPublicLink(): bool
    {
        return self::publicBase() !== '';
    }

    /** The name certificates and shared badges are issued under. */
    public static function issuerName(): string
    {
        $name = trim((string) Settings::get('certificate.issuer', ''));
        return $name !== '' ? $name : (string) (Settings::get('app_name', 'LMS Platform') ?? 'LMS Platform');
    }

    /** The certificate's public link: validation page and Open Badge in one. */
    public static function badgeUrl(string $serial): string
    {
        $base = self::publicBase();
        if ($base === '') {
            return '';
        }
        return $base . (str_contains($base, '?') ? '&' : '?') . 'cid=' . rawurlencode($serial);
    }

    /** The link printed on a certificate as a QR code. */
    public static function validationUrl(string $serial): string
    {
        return self::badgeUrl($serial);
    }

    /** The baked Open Badge PNG (carries its assertion URL) for a certificate. */
    public static function badgeImageUrl(string $serial): string
    {
        $url = self::badgeUrl($serial);
        return $url === '' ? '' : $url . '&image=1';
    }

    /** LinkedIn "Add to profile" link, prefilled for this certificate. */
    public static function linkedInUrl(array $course, array $completion): string
    {
        $serial = (string) ($completion['serial'] ?? '');
        $at     = Database::epoch((string) ($completion['completed_at'] ?? ''));
        $q = [
            'startTask'        => 'CERTIFICATION_NAME',
            'name'             => (string) ($course['title'] ?? ''),
            'organizationName' => self::issuerName(),
            'certUrl'          => self::validationUrl($serial),
            'certId'           => $serial,
        ];
        if ($at !== null) {
            $q['issueYear']  = date('Y', $at);
            $q['issueMonth'] = date('n', $at);
        }
        return 'https://www.linkedin.com/profile/add?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Record a completion once the course is finished. Idempotent.
     *
     * @return array<string, mixed>|null
     */
    public static function recordIfComplete(int $userId, array $course): ?array
    {
        $courseId = (int) $course['id'];
        $existing = self::getCompletion($userId, $courseId);
        if ($existing !== null) {
            return $existing;
        }
        if ((int) ($course['issues_certificate'] ?? 1) !== 1) {
            return null;
        }
        $progress = LessonService::courseProgress($userId, $courseId);
        if ($progress['total'] === 0 || $progress['percent'] < 100) {
            return null;
        }
        if ((int) ($course['require_assessment_pass'] ?? 0) === 1
            && !AssessmentService::courseAssessmentsPassed($userId, $courseId)) {
            return null;
        }

        $serial = self::makeSerial();
        // INSERT IGNORE: two requests can race on unique(user, course).
        Database::run(
            'INSERT IGNORE INTO course_completions (user_id, course_id, serial) VALUES (?, ?, ?)',
            [$userId, $courseId, $serial]
        );
        AuditLog::record('course_completed', $userId, 'course', $courseId);
        $completion = self::getCompletion($userId, $courseId);
        if ($completion !== null) {
            NotificationService::courseCompleted($userId, $course, $completion);
        }
        return $completion;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getCompletion(int $userId, int $courseId): ?array
    {
        $row = Database::run(
            'SELECT * FROM course_completions WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetch();
        return $row ?: null;
    }

    /** Drop the completion when progress has fallen below 100%. */
    public static function revokeIfIncomplete(int $userId, array $course): void
    {
        $courseId = (int) $course['id'];
        if (self::getCompletion($userId, $courseId) === null) {
            return;
        }
        $progress = LessonService::courseProgress($userId, $courseId);
        if ($progress['total'] === 0 || $progress['percent'] < 100) {
            Database::run(
                'DELETE FROM course_completions WHERE user_id = ? AND course_id = ?',
                [$userId, $courseId]
            );
            AuditLog::record('course_completion_revoked', $userId, 'course', $courseId);
        }
    }

    /**
     * Admin revoke, whatever the progress. A learner who is still complete gets
     * a fresh serial on their next visit. Returns true if a row was removed.
     */
    public static function revoke(int $userId, int $courseId, ?int $actorId = null): bool
    {
        if (self::getCompletion($userId, $courseId) === null) {
            return false;
        }
        Database::run(
            'DELETE FROM course_completions WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        );
        AuditLog::record('certificate_revoked', $actorId, 'course', $courseId, 'user=' . $userId);
        return true;
    }

    /**
     * Whether the certificate is on offer right now. Checked live, so a new
     * lesson or a changed course setting takes effect at once.
     */
    public static function available(int $userId, array $course): bool
    {
        $courseId = (int) $course['id'];
        if (self::getCompletion($userId, $courseId) === null) {
            return false;
        }
        $progress = LessonService::courseProgress($userId, $courseId);
        if ($progress['total'] === 0 || $progress['percent'] < 100) {
            return false;
        }
        if ((int) ($course['issues_certificate'] ?? 1) !== 1) {
            return false;
        }
        if ((int) ($course['require_assessment_pass'] ?? 0) === 1
            && !AssessmentService::courseAssessmentsPassed($userId, $courseId)) {
            return false;
        }
        return true;
    }

    /**
     * Completed courses for a user, most recent first.
     *
     * @return array<int, array>
     */
    public static function listForUser(int $userId): array
    {
        return Database::run(
            'SELECT cc.*, c.title FROM course_completions cc
             JOIN courses c ON c.id = cc.course_id
             WHERE cc.user_id = ? ORDER BY cc.completed_at DESC',
            [$userId]
        )->fetchAll();
    }

    /**
     * Record or re-date a completion (admin force completion). Sends no
     * notification. The serial's year follows the completion date.
     */
    public static function recordAt(int $userId, int $courseId, string $completedAtUtc): void
    {
        $year = substr($completedAtUtc, 0, 4);
        $existing = self::getCompletion($userId, $courseId);
        if ($existing === null) {
            Database::run(
                'INSERT INTO course_completions (user_id, course_id, serial, completed_at) VALUES (?, ?, ?, ?)',
                [$userId, $courseId, self::makeSerial($year), $completedAtUtc]
            );
            return;
        }
        $serial = (string) preg_replace('/^LMS-\d{4}-/', 'LMS-' . $year . '-', (string) $existing['serial']);
        Database::run(
            'UPDATE course_completions SET completed_at = ?, serial = ? WHERE user_id = ? AND course_id = ?',
            [$completedAtUtc, $serial, $userId, $courseId]
        );
    }

    private static function makeSerial(?string $year = null): string
    {
        return 'LMS-' . ($year ?? date('Y')) . '-' . strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * Faded PNG data URI of the course cover for the certificate background.
     * Null when there is no cover or GD is missing.
     */
    private static function coverDataUri(array $course): ?string
    {
        $mediaId = (int) ($course['cover_media_id'] ?? 0);
        if ($mediaId <= 0 || !function_exists('imagecreatetruecolor')) {
            return null;
        }
        $media = MediaService::getById($mediaId);
        if ($media === null) {
            return null;
        }
        $path = MediaService::path($media);
        if (!is_file($path)) {
            return null;
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            return null;
        }

        // Canvas matches the certificate's inner box aspect ratio.
        $cw = 1035;
        $ch = 700;
        $canvas = imagecreatetruecolor($cw, $ch);
        $white  = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);

        // Fit inside the canvas, centered.
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = min($cw / $sw, $ch / $sh);
        $dw = (int) round($sw * $scale);
        $dh = (int) round($sh * $scale);
        $dx = (int) round(($cw - $dw) / 2);
        $dy = (int) round(($ch - $dh) / 2);

        // Merge a white layer holding the cover at low opacity.
        $layer = imagecreatetruecolor($cw, $ch);
        imagefill($layer, 0, 0, imagecolorallocate($layer, 255, 255, 255));
        imagecopyresampled($layer, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
        imagecopymerge($canvas, $layer, 0, 0, 0, 0, $cw, $ch, 12); // 12% opacity

        ob_start();
        imagepng($canvas);
        $png = (string) ob_get_clean();

        imagedestroy($src);
        imagedestroy($layer);
        imagedestroy($canvas);

        return 'data:image/png;base64,' . base64_encode($png);
    }

    /** Render the certificate to a PDF byte string. */
    public static function renderPdf(array $user, array $course, array $completion): string
    {
        $app   = appName();
        $name  = trim((string) ($user['full_name'] ?? '')) !== '' ? $user['full_name'] : $user['username'];
        $date  = date('F j, Y', Database::epoch((string) $completion['completed_at']) ?? time());
        $brand = theme()['brand_color'] ?? '#D71105';

        // Credit hours are optional.
        $hours    = CourseService::formatHours($course['certificate_hours'] ?? null);
        $hoursRow = '';
        if ($hours !== null) {
            $hoursRow = '<div class="hours">' . e($hours) . ' ' . ($hours === '1' ? 'hour' : 'hours')
                . ' of instruction</div>';
        }

        // Embedded as a data URI: dompdf runs with remote fetches off.
        $coverImg = '';
        $coverUri = self::coverDataUri($course);
        if ($coverUri !== null) {
            $coverImg = '<img class="bg" src="' . $coverUri . '" alt="">';
        }

        // QR code, only when there is a public validation page.
        $qrHtml = '';
        if (self::hasPublicLink()) {
            $qrUri  = Qr::pngDataUri(self::validationUrl((string) $completion['serial']));
            $qrHtml = '<div class="qr"><img src="' . $qrUri . '" alt=""><div>SCAN TO VALIDATE</div></div>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . '@page { margin: 0; }'
            . 'body { font-family: DejaVu Serif, serif; margin: 0; }'
            . '.frame { margin: 20px; border: 6px solid ' . e($brand) . '; padding: 18px; height: 700px; position: relative; }'
            . '.inner { border: 1px solid #ccc; height: 698px; position: relative; }'
            . '.bg { position: absolute; top: 0; left: 0; width: 100%; height: 100%; }'
            . '.content { position: relative; text-align: center; padding: 150px 44px 0; }'
            . '.eyebrow { letter-spacing: 4px; text-transform: uppercase; color: #666; font-size: 13px; }'
            . 'h1 { font-size: 40px; margin: 8px 0 24px; color: ' . e($brand) . '; }'
            . '.name { font-size: 32px; margin: 18px 0; font-weight: bold; }'
            . '.course { font-size: 22px; margin: 12px 0 28px; }'
            . '.hours { font-size: 16px; color: #333; margin-top: -12px; }'
            . '.meta { color: #555; font-size: 14px; margin-top: 30px; }'
            . '.issuer { color: #555; font-size: 13px; margin-top: 8px; }'
            . '.serial { position: absolute; left: 0; bottom: 56px; width: 100%; text-align: center;'
            . ' color: #000; font-weight: bold; font-size: 12px; letter-spacing: 1px; }'
            . '.qr { position: absolute; right: 16px; top: 18px; width: 120px; text-align: center; }'
            . '.qr img { width: 96px; height: 96px; }'
            . '.qr div { color: #777; font-size: 8px; margin-top: 2px; letter-spacing: 1px; white-space: nowrap; }'
            . '</style></head><body><div class="frame"><div class="inner">' . $coverImg . '<div class="content">'
            . '<div class="eyebrow">Certificate of Completion</div>'
            . '<div class="lead">This certifies that</div>'
            . '<div class="name">' . e((string) $name) . '</div>'
            . '<div class="lead">has successfully completed</div>'
            . '<h1>' . e((string) $course['title']) . '</h1>'
            . $hoursRow
            . '<div class="meta">Completed on ' . e($date) . '</div>'
            . '<div class="issuer">Issued by ' . e($app) . '</div>'
            . '</div>'
            . '<div class="serial">Certificate ' . e((string) $completion['serial']) . '</div>'
            . $qrHtml
            . '</div></div></body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Serif');
        // Dompdf's default font cache is under the read-only web root.
        $cacheDir = '/persistent/cache/dompdf';
        if (is_dir($cacheDir) || @mkdir($cacheDir, 0750, true)) {
            $options->set('fontCache', $cacheDir);
            $options->set('tempDir', $cacheDir);
        }
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        return (string) $dompdf->output();
    }
}
