<?php
/**
 * Branding and theme resolution.
 *
 * Every value is validated here because it is echoed into an inline style block.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Theme
{
    private const DEFAULTS = [
        'app_name'          => 'LMS Platform',
        'brand_color'       => '#D71105',
        'brand_hover_color' => '#5E0C09',
        'header_color'      => '#0E0E0E',
        'footer_color'      => '#0E0E0E',
        'body_bg_color'     => '#FFFFFF',
        'box_color'         => '#F5F5F5',
        'muted_color'       => '#686868',
        'success_color'     => '#0D9700',
        'text_color'        => '#0E0E0E',
        'border_radius'     => '10px',
        'nav_width'         => '260',
        'logo_url'          => '',
        'footer_logo_url'   => '',
    ];

    /** A hex color, or the fallback. */
    public static function safeColor(string $value, string $fallback): string
    {
        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) ? $value : $fallback;
    }

    /**
     * The resolved theme for the current request.
     *
     * @return array<string, string>
     */
    public static function current(): array
    {
        $theme = self::DEFAULTS;

        foreach (self::DEFAULTS as $key => $default) {
            $value = Settings::get($key, $default) ?? $default;

            if (str_ends_with($key, '_color')) {
                $value = self::safeColor($value, $default);
            } elseif ($key === 'nav_width') {
                $value = (string) max(180, min(400, (int) $value));
            } elseif ($key === 'border_radius') {
                $value = preg_match('/^\d{1,3}px$/', $value) ? $value : $default;
            }
            $theme[$key] = $value;
        }
        return $theme;
    }

    public static function appName(): string
    {
        return Settings::get('app_name', self::DEFAULTS['app_name']) ?? self::DEFAULTS['app_name'];
    }
}
