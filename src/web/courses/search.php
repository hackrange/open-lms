<?php
/**
 * In-course search results page, opened in a new tab so the learner keeps
 * their place. Rendered server-side; assets/js/course-search.js refines the
 * results live through courses/search-suggest.php.
 *
 * Scoped to one course: public token plus a CourseService::canViewContent()
 * check. See SearchService.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\SearchService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null) {
    http_response_code(404);
    $pageTitle = 'Search';
    require __DIR__ . '/../includes/layout/header.php';
    echo '<div class="alert alert-error"><i class="bi bi-exclamation-triangle"></i> Course not found.</div>';
    require __DIR__ . '/../includes/layout/footer.php';
    return;
}
if (!CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    $pageTitle = 'Search';
    require __DIR__ . '/../includes/layout/header.php';
    echo '<div class="alert alert-error"><i class="bi bi-lock"></i> You do not have access to this course.</div>';
    require __DIR__ . '/../includes/layout/footer.php';
    return;
}

$query = (string) ($_GET['q'] ?? '');
$found = SearchService::inCourse($course, $uid, $query);

$courseToken = CourseService::publicId($course);

/**
 * Escape text and wrap each query word in <mark>. Returns safe HTML.
 *
 * @param array<int, string> $words lowercase query words
 */
function search_highlight(string $text, array $words): string
{
    if ($text === '') {
        return '';
    }
    $words = array_filter($words, static fn (string $w): bool => $w !== '');
    if ($words === []) {
        return e($text);
    }
    $pattern = '/(' . implode('|', array_map(
        static fn (string $w): string => preg_quote($w, '/'),
        $words
    )) . ')/iu';
    $segments = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $html = '';
    foreach ($segments as $i => $segment) {
        // Odd indices are the captured (matching) segments.
        $html .= ($i % 2 === 1) ? '<mark>' . e($segment) . '</mark>' : e($segment);
    }
    return $html;
}

$pageTitle   = 'Search - ' . $course['title'];
$currentPage = '';
require __DIR__ . '/../includes/layout/header.php';
?>

<div style="display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:14px; flex-wrap:wrap;">
    <a class="muted" href="/courses/view.php?c=<?= e($courseToken) ?>">
        <i class="bi bi-arrow-left"></i> <?= e($course['title']) ?>
    </a>
</div>

<h1 style="margin:0 0 4px; font-size:1.4rem;">Search this course</h1>
<p class="muted" style="margin:0 0 18px;">Results come only from <strong><?= e($course['title']) ?></strong>.</p>

<?php
// The inline (same-tab) variant of the search box, live-enhanced by JS.
$searchInline = true;
$searchQuery  = $query;
require __DIR__ . '/../includes/partials/course-search-box.php';
?>

<div id="courseSearchResults" data-course="<?= e($courseToken) ?>" aria-live="polite">
    <p class="muted course-search-count" id="courseSearchCount">
        <?php if ($found['query'] === '' || $found['words'] === []): ?>
            Type at least two characters to search.
        <?php elseif ($found['count'] === 0): ?>
            Nothing in this course matches <strong><?= e($found['query']) ?></strong>.
        <?php else: ?>
            <?= e((string) $found['count']) ?> result<?= $found['count'] === 1 ? '' : 's' ?>
            match<?= $found['count'] === 1 ? 'es' : '' ?> <strong><?= e($found['query']) ?></strong>.
        <?php endif; ?>
    </p>

    <ul class="search-result-list" id="courseSearchList" style="list-style:none; padding:0; margin:14px 0 0;">
        <?php foreach ($found['results'] as $r): ?>
            <li class="search-result">
                <a class="search-result-link" href="<?= e($r['url']) ?>">
                    <div class="search-result-head">
                        <span class="search-result-type"><i class="bi <?= e($r['icon'] ?? 'bi-journal-text') ?>"></i> <?= e($r['type']) ?></span>
                        <?php if ($r['chapter'] !== ''): ?>
                            <span class="search-result-chapter"><i class="bi bi-folder2"></i> <?= e($r['chapter']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="search-result-title"><?= search_highlight($r['title'], $found['words']) ?></div>
                    <?php if ($r['snippet'] !== ''): ?>
                        <div class="search-result-snippet"><?= search_highlight($r['snippet'], $found['words']) ?></div>
                    <?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/course-search.js')) ?>"></script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
