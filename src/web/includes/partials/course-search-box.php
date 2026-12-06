<?php
/**
 * Reusable "search this course" box.
 *
 * Author: Tim Rice
 *
 * Expects $course. Results open in a new tab unless $searchInline is set.
 *
 * Optional vars in scope:
 *   $searchInline (bool)  - submit in place instead of a new tab (results page)
 *   $searchQuery  (string)- pre-fill the input (results page)
 */

declare(strict_types=1);

if (!defined('APP_ROOT') || !isset($course) || !is_array($course)) {
    return;
}

$searchToken = \Lms\CourseService::publicId($course);
$searchIsInline = !empty($searchInline);
$searchValue = (string) ($searchQuery ?? '');
?>
<form class="course-search" role="search" action="/courses/search.php" method="get"
      <?= $searchIsInline ? 'data-course-search-inline="1"' : 'target="_blank" rel="noopener"' ?>>
    <input type="hidden" name="c" value="<?= e($searchToken) ?>">
    <div class="course-search-box">
        <i class="bi bi-search course-search-icon" aria-hidden="true"></i>
        <input type="search" name="q" class="course-search-input" id="courseSearchInput"
               value="<?= e($searchValue) ?>"
               placeholder="Search this course&hellip;" autocomplete="off"
               aria-label="Search this course">
        <button type="submit" class="course-search-submit">
            <span>Search</span>
            <?php if (!$searchIsInline): ?>
                <i class="bi bi-box-arrow-up-right" aria-hidden="true" title="Opens in a new tab"></i>
            <?php endif; ?>
        </button>
    </div>
</form>
