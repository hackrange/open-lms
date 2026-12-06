<?php
/**
 * Server-rendered SVG chart helpers (no external library, CSP-safe).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (!function_exists('render_bar_chart')) {
    /**
     * Render a vertical bar chart as inline SVG.
     *
     * @param array<int, array{label:string, value:int|float, caption?:string}> $bars
     */
    function render_bar_chart(array $bars, int $height = 200): string
    {
        if ($bars === []) {
            return '<p class="muted">No data yet.</p>';
        }
        $max      = max(1, (int) max(array_map(static fn ($b) => $b['value'], $bars)));
        $count    = count($bars);
        $barW     = 34;
        $gap      = 10;
        $padL     = 8;
        $padTop   = 10;
        $padBot   = 34;
        $plotH    = $height - $padTop - $padBot;
        $width    = $padL * 2 + $count * $barW + ($count - 1) * $gap;

        $svg  = '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" height="' . $height
              . '" role="img" preserveAspectRatio="xMidYMid meet" style="max-width:100%;overflow:visible;">';

        $x = $padL;
        foreach ($bars as $b) {
            $val = (float) $b['value'];
            $h   = $val > 0 ? max(2, (int) round(($val / $max) * $plotH)) : 0;
            $y   = $padTop + ($plotH - $h);
            $mid = $x + $barW / 2;

            if ($h > 0) {
                $svg .= '<rect x="' . $x . '" y="' . $y . '" width="' . $barW . '" height="' . $h
                      . '" rx="3" fill="var(--brand)"><title>' . e((string) ($b['caption'] ?? $b['value'])) . '</title></rect>';
                $svg .= '<text x="' . $mid . '" y="' . ($y - 4) . '" text-anchor="middle" font-size="10" fill="var(--muted)">'
                      . e((string) $b['value']) . '</text>';
            }
            $svg .= '<text x="' . $mid . '" y="' . ($height - 18) . '" text-anchor="middle" font-size="9" fill="var(--muted)">'
                  . e((string) $b['label']) . '</text>';
            $x += $barW + $gap;
        }
        $svg .= '</svg>';
        return $svg;
    }
}

if (!function_exists('render_mini_bar')) {
    /** A single horizontal proportion bar for inline use in tables. */
    function render_mini_bar(float $value, float $max, string $caption = ''): string
    {
        $pct = $max > 0 ? min(100, round(($value / $max) * 100)) : 0;
        return '<div style="background:var(--box);border-radius:4px;height:10px;width:120px;display:inline-block;vertical-align:middle;overflow:hidden;" title="'
             . e($caption) . '"><div style="background:var(--brand);height:10px;width:' . $pct . '%;"></div></div>';
    }
}
