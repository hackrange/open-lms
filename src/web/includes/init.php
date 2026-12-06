<?php
/**
 * Application bootstrap.
 *
 * Every entry point begins with:  require_once __DIR__ . '/../includes/init.php';
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// Composer autoload when present; otherwise a minimal PSR-4 loader for Lms\.
$autoload = APP_ROOT . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Lms\\')) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, 4));
    $file = APP_ROOT . '/includes/classes/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use Lms\Config;
use Lms\Session;
use Lms\Security;
use Lms\Theme;
use Lms\Auth;
use Lms\Settings;

Config::load(APP_ROOT . '/config/config.php');

// Display timezone: the admin setting, then the config file, then UTC.
$appTimezone = (string) Config::get('app.timezone', 'UTC');
try {
    $appTimezone = (string) (Settings::get('general.timezone', $appTimezone) ?: $appTimezone);
} catch (\Throwable $e) {
    // database not ready (first boot)
}
if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
    $appTimezone = 'UTC';
}
date_default_timezone_set($appTimezone);

if ((bool) Config::get('app.debug', false)) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('display_errors', '0');
}

// Sessionless endpoints (a TV fetching a cast video) define LMS_NO_SESSION.
if (!defined('LMS_NO_SESSION')) {
    Session::start();
}
Security::sendSecurityHeaders();

// Enforced here so it covers entry points that skip Acl::requireAuth().
if (PHP_SAPI !== 'cli' && !defined('LMS_NO_SESSION') && isset($_SESSION['user_id'])) {
    \Lms\Acl::enforcePasswordChange(Auth::currentUser());
}

// WAF allowlist learning, when switched on in Lockdown.
if (\Lms\WafService::learnEnabled()) {
    \Lms\WafService::observeRequest();
}

// ---------------------------------------------------------------- view helpers

/** HTML-escape. Use on every dynamic value in a template. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Translation placeholder: returns the fallback, or the key. */
function t(string $key, ?string $fallback = null): string
{
    return $fallback ?? $key;
}

function currentUser(): ?array
{
    return Auth::currentUser();
}

/**
 * @return array<string, string>
 */
function theme(): array
{
    static $theme = null;
    if ($theme === null) {
        $theme = Theme::current();
    }
    return $theme;
}

function appName(): string
{
    return Theme::appName();
}

function csrfToken(): string
{
    return Security::csrfToken();
}

/** Hidden CSRF input for forms. */
function csrfField(): string
{
    $name = (string) Config::get('security.csrf_token_name', 'csrf_token');
    return '<input type="hidden" name="' . e($name) . '" value="' . e(csrfToken()) . '">';
}

function redirect(string $path, int $status = 302): never
{
    header('Location: ' . $path, true, $status);
    exit;
}

/**
 * Keep one message for the page a redirect lands on. Answer every POST with
 * a redirect and a flash, so a reload cannot resubmit it.
 *
 * @param string $kind 'notice' or 'error'
 */
function flash(string $kind, string $message): void
{
    $_SESSION['flash'][$kind] = $message;
}

/**
 * Read and clear the messages left for this render.
 *
 * @return array{notice: string, error: string}
 */
function takeFlash(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return [
        'notice' => (string) ($f['notice'] ?? ''),
        'error'  => (string) ($f['error'] ?? ''),
    ];
}

/** A static asset URL with a cache-busting ?v= stamp from the file's mtime. */
function asset(string $path): string
{
    $mtime = @filemtime(APP_ROOT . $path);
    return $mtime !== false ? $path . '?v=' . $mtime : $path;
}

/** Opaque course view URL (public token, never the sequential id). */
function courseUrl(int|array $course, string $extra = ''): string
{
    return '/courses/view.php?c=' . \Lms\CourseService::publicId($course) . $extra;
}

/** Opaque lesson view URL. */
function lessonUrl(int|array $lesson, string $extra = ''): string
{
    return '/lessons/view.php?c=' . \Lms\LessonService::publicId($lesson) . $extra;
}

/** A database datetime (UTC) in the display timezone; '' for empty values. */
function fmtDateTime(?string $dbUtc, string $format = 'M j, Y g:i A T'): string
{
    if ($dbUtc === null || $dbUtc === '' || str_starts_with($dbUtc, '0000-00-00')) {
        return '';
    }
    try {
        $dt = new DateTime($dbUtc, new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $dt->format($format);
    } catch (\Throwable $e) {
        return $dbUtc;
    }
}

/**
 * A form's date or datetime-local value (display timezone) as the UTC string
 * the database stores, or null. The inverse of fmtDateTime().
 */
function dbDateTime(?string $localInput): ?string
{
    $value = trim((string) $localInput);
    if ($value === '') {
        return null;
    }
    try {
        // A bare date means the start of that day in the display zone.
        $dt = new DateTime(str_replace('T', ' ', $value), new DateTimeZone(date_default_timezone_get()));
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    } catch (\Throwable $e) {
        return null;
    }
}

/** Opaque media URL; '' for no asset. */
function mediaUrl(int|array $media, bool $download = false): string
{
    $t = \Lms\MediaService::publicId($media);
    return $t === '' ? '' : '/media.php?c=' . $t . ($download ? '&download=1' : '');
}

/** The "Try It Now" live-lab launch button, also used by the [[trylab]] shortcode. */
function labLaunchButton(int $lessonId, string $label = 'Try It Now'): string
{
    // The launch is refused server side on a phone; say why up front.
    if (\Lms\Device::isPhone()) {
        return '<div class="alert alert-info"><i class="bi bi-laptop"></i> '
             . 'Live labs need a keyboard and a full screen, so they do not run on a phone. '
             . 'Open this lesson on a computer to start the lab.</div>';
    }

    return '<a class="btn trylab-btn" href="/lessons/guac-launch.php?id=' . (int) $lessonId
        . '" target="_blank" rel="noopener"><i class="bi bi-play-circle"></i> ' . e($label) . '</a>';
}

/**
 * The user's Guacamole connections from the session cache only (for the nav).
 * labConnectionsRefresh() does the API call and updates the cache.
 *
 * @return list<string>
 */
function labConnectionsCached(int $userId): array
{
    $c = $_SESSION['lab_conns'] ?? null;
    return (is_array($c) && (int) ($c['uid'] ?? 0) === $userId)
        ? array_values((array) ($c['names'] ?? [])) : [];
}

function labConnectionsRefresh(int $userId): array
{
    $names = \Lms\GuacamoleService::connectionNames($userId);
    $_SESSION['lab_conns'] = ['uid' => $userId, 't' => time(), 'names' => $names];
    return $names;
}

/** The "Downloads" card for a lesson's attachments, or '' when there are none. */
function labDownloadsHtml(array $lesson): string
{
    $downloads = \Lms\MediaService::lessonDownloads((int) ($lesson['id'] ?? 0));
    if ($downloads === []) {
        return '';
    }
    $human = static function (int $bytes): string {
        if ($bytes >= 1048576) { return number_format($bytes / 1048576, 1) . ' MB'; }
        if ($bytes >= 1024) { return (string) (int) round($bytes / 1024) . ' KB'; }
        return $bytes . ' B';
    };
    $items = '';
    foreach ($downloads as $d) {
        $icon = ($d['kind'] ?? '') === 'pdf' ? 'bi-file-earmark-pdf' : 'bi-file-earmark-arrow-down';
        $items .= '<li style="margin:6px 0;"><i class="bi ' . $icon . '"></i> '
                . '<a href="' . e(mediaUrl($d, true)) . '">' . e((string) $d['original_name']) . '</a> '
                . '<span class="muted" style="font-size:0.85rem;">(' . e($human((int) $d['size_bytes'])) . ')</span></li>';
    }
    return '<div class="card lesson-downloads" style="margin-top:14px;">'
         . '<h3><i class="bi bi-download"></i> Downloads</h3>'
         . '<ul style="list-style:none; padding:0; margin:0;">' . $items . '</ul></div>';
}

/**
 * The "Open in Excel Online" button for the [[excelonline]] shortcode, or ''
 * unless OIDC is configured and the learner's address is in a tenant domain.
 */
function excelOnlineHtml(): string
{
    $user = currentUser();
    if (!\Lms\OidcService::officeAvailableFor($user)) {
        return '';
    }
    $url = \Lms\OidcService::excelUrl((string) ($user['email'] ?? ''));
    return '<div class="card" style="margin:14px 0;">'
         . '<h3><i class="bi bi-file-earmark-spreadsheet"></i> Prefer the browser?</h3>'
         . '<p class="muted" style="margin-top:0;">Your account can open Excel on the web, so you can do this '
         . 'without starting a lab. Download the six files above, then upload them to Excel Online.</p>'
         . '<p><a class="btn" href="' . e($url) . '" target="_blank" rel="noopener">'
         . '<i class="bi bi-box-arrow-up-right"></i> Open Excel Online</a></p>'
         . '</div>';
}

function cspNonce(): string
{
    return Security::cspNonce();
}
