<?php
/**
 * QR code rendering for TOTP enrollment and certificates, done on the server
 * so the secret never goes to a third-party service.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

final class Qr
{
    public static function svg(string $data, int $size = 220): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size), new SvgImageBackEnd());
        $writer   = new Writer($renderer);
        return $writer->writeString($data);
    }

    /** A PNG data URI, for the certificate PDF (dompdf only embeds data URIs). */
    public static function pngDataUri(string $data, int $size = 300): string
    {
        $writer = new Writer(new GDLibRenderer($size, 1));
        return 'data:image/png;base64,' . base64_encode($writer->writeString($data));
    }
}
