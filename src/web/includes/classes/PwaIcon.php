<?php
/**
 * Square PNG icon for the installed web app: the uploaded logo on the header
 * color, or a drawn mortarboard when there is no logo.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PwaIcon
{
    /** The only sizes that render; the route is public. Keep in step with manifest.php. */
    private const SIZES = [192, 512];

    /** Share of the tile the artwork may occupy. Maskable icons get cropped, so they keep more margin. */
    private const INSET          = 0.78;
    private const INSET_MASKABLE = 0.58;

    public static function serve(int $size, bool $maskable = false): never
    {
        if (!in_array($size, self::SIZES, true)) {
            http_response_code(404);
            exit;
        }

        $png = self::render($size, $maskable);

        header('Content-Type: image/png');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        header('Content-Length: ' . (string) strlen($png));
        echo $png;
        exit;
    }

    private static function render(int $size, bool $maskable): string
    {
        $theme = Theme::current();
        $im    = imagecreatetruecolor($size, $size);

        [$r, $g, $b] = self::rgb((string) ($theme['header_color'] ?? ''), 29, 29, 29);
        imagefilledrectangle($im, 0, 0, $size, $size, imagecolorallocate($im, $r, $g, $b));

        $box = (int) round($size * ($maskable ? self::INSET_MASKABLE : self::INSET));
        $pad = intdiv($size - $box, 2);

        $logo = Branding::path('logo');
        if ($logo === null || !self::drawLogo($im, $logo, $pad, $box)) {
            self::drawMortarboard($im, $pad, $box);
        }

        ob_start();
        imagepng($im, null, 9);
        $png = (string) ob_get_clean();
        imagedestroy($im);

        return $png;
    }

    /** Center the uploaded logo inside the box, keeping its proportions. */
    private static function drawLogo(\GdImage $im, string $path, int $pad, int $box): bool
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return false;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return false;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            imagedestroy($src);
            return false;
        }

        $scale = min($box / $sw, $box / $sh);
        $dw    = max(1, (int) round($sw * $scale));
        $dh    = max(1, (int) round($sh * $scale));

        imagealphablending($im, true);
        imagecopyresampled(
            $im, $src,
            $pad + intdiv($box - $dw, 2), $pad + intdiv($box - $dh, 2),
            0, 0,
            $dw, $dh, $sw, $sh
        );
        imagedestroy($src);

        return true;
    }

    /** Fallback graduation cap, drawn in fractions of the box so it is sharp at every size. */
    private static function drawMortarboard(\GdImage $im, int $pad, int $box): void
    {
        $white = imagecolorallocate($im, 255, 255, 255);

        $pt = static function (array $pairs) use ($pad, $box): array {
            $out = [];
            foreach ($pairs as [$x, $y]) {
                $out[] = (int) round($pad + $x * $box);
                $out[] = (int) round($pad + $y * $box);
            }
            return $out;
        };

        // The board: a square seen in perspective.
        imagefilledpolygon($im, $pt([[0.50, 0.14], [1.00, 0.38], [0.50, 0.62], [0.00, 0.38]]), $white);

        // The cap below it, narrowing towards the crown.
        imagefilledpolygon($im, $pt([[0.22, 0.46], [0.78, 0.46], [0.70, 0.84], [0.30, 0.84]]), $white);

        // The tassel, hanging from the right corner of the board.
        $x = (int) round($pad + 0.955 * $box);
        imagefilledrectangle(
            $im,
            $x - max(1, intdiv($box, 90)), (int) round($pad + 0.40 * $box),
            $x + max(1, intdiv($box, 90)), (int) round($pad + 0.72 * $box),
            $white
        );
        $rr = max(2, (int) round($box * 0.07));
        imagefilledellipse($im, $x, (int) round($pad + 0.76 * $box), $rr, $rr, $white);
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex, int $dr, int $dg, int $db): array
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (strlen($hex) !== 6 || preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) {
            return [$dr, $dg, $db];
        }

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }
}
