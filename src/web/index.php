<?php
/**
 * Dashboard (authenticated landing page).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\Database;
use Lms\CourseService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$enrolledCount = (int) Database::run(
    "SELECT COUNT(*) FROM enrollments WHERE user_id = ? AND status = 'active'",
    [$uid]
)->fetchColumn();

$canManageCourses = Acl::hasPermission($uid, 'course.edit') || Acl::hasPermission($uid, 'course.create');

// Featured course banner, only for users who may open the course.
$featuredId = CourseService::featuredId();
$featured   = $featuredId > 0 ? CourseService::getById($featuredId) : null;
$showFeatured = $featured !== null
    && (($featured['status'] ?? '') === 'published' || CourseService::canViewContent($uid, $featured));

// evaluate() is throttled, so calling it on every dashboard load is fine.
$newBadges    = \Lms\BadgeService::evaluate($uid);
$recentBadges = \Lms\BadgeService::recentFor($uid, 5);

$pageTitle   = 'Dashboard';
$currentPage = 'dashboard';
require __DIR__ . '/includes/layout/header.php';
require __DIR__ . '/includes/partials/badge-awards.php';
?>

<div class="alert alert-info">
    Welcome back, <strong><?= e($user['full_name'] ?: $user['username']) ?></strong>.
</div>

<?php if ($recentBadges !== []): ?>
    <?php // The learner's most recent badges, as a strip that links to the rest. ?>
    <div class="card badge-strip-card">
        <div class="badge-strip-head">
            <h3><i class="bi bi-trophy-fill"></i> Your latest badges</h3>
            <a class="btn btn-secondary btn-sm" href="/badges.php">All badges</a>
        </div>
        <div class="badge-strip">
            <?php foreach ($recentBadges as $b): ?>
                <?php $strip = \Lms\BadgeService::TIERS[$b['tier']] ?? ['color' => 'var(--muted)']; ?>
                <span class="badge-chip" style="--badge-color: <?= e($strip['color']) ?>;"
                      title="<?= e((string) $b['blurb']) ?>">
                    <i class="bi <?= e((string) $b['icon']) ?>"></i> <?= e((string) $b['name']) ?>
                </span>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($showFeatured): ?>
    <div class="card" style="text-align:center; margin-bottom:18px;">
        <?php if (!empty($featured['cover_media_id'])): ?>
            <img src="<?= e(mediaUrl((int) $featured['cover_media_id'])) ?>"
                 alt="<?= e($featured['title']) ?>"
                 style="width:100%; max-width:520px; height:auto; border-radius:var(--radius);">
        <?php endif; ?>
        <h2 style="margin:14px 0 4px;"><?= e($featured['title']) ?></h2>
        <?php if (($featured['summary'] ?? '') !== ''): ?>
            <p class="muted" style="margin:0 auto 14px; max-width:640px; text-align:left;"><?= e($featured['summary']) ?></p>
        <?php endif; ?>
        <a class="btn" href="/courses/view.php?c=<?= e(\Lms\CourseService::publicId($featured)) ?>">
            <i class="bi bi-box-arrow-in-right"></i> Open course
        </a>
    </div>
<?php endif; ?>

<div class="card-grid">
    <a class="card" href="/courses/my-courses.php" style="color:inherit;">
        <h3><i class="bi bi-journal-bookmark"></i> My Courses</h3>
        <p class="muted"><?= e((string) $enrolledCount) ?> active enrollment<?= $enrolledCount === 1 ? '' : 's' ?></p>
    </a>

    <a class="card" href="/courses/catalog.php" style="color:inherit;">
        <h3><i class="bi bi-grid"></i> Course Catalog</h3>
        <p class="muted">Browse courses open for enrollment.</p>
    </a>

    <?php
    // The learner's own cohort score; the ranking is on the leaderboard page.
    $myGroups = \Lms\LeaderboardService::groupsForUser($uid);
    $myScore  = $myGroups === []
        ? null
        : \Lms\LeaderboardService::forUserInGroup($uid, (int) $myGroups[0]['id']);
    ?>
    <?php if ($myScore !== null): ?>
        <a class="card" href="/leaderboard.php" style="color:inherit;">
            <h3><i class="bi bi-trophy"></i> Your Score</h3>
            <p class="stat"><?= e((string) $myScore['score']) ?>
                <span class="muted">/ <?= e((string) \Lms\LeaderboardService::maxScore()) ?></span></p>
            <p class="muted"><i class="bi <?= e($myScore['tier']['icon']) ?>"></i>
                <?= e($myScore['tier']['name']) ?>, rank <?= e((string) $myScore['rank']) ?>
                in <?= e((string) $myGroups[0]['name']) ?></p>
        </a>
    <?php endif; ?>

    <?php if ($canManageCourses): ?>
        <a class="card" href="/courses/manage.php" style="color:inherit;">
            <h3><i class="bi bi-kanban"></i> Manage Courses</h3>
            <p class="muted">Create and edit the courses you teach.</p>
        </a>
    <?php endif; ?>

    <?php if (Acl::isAdmin($uid)): ?>
        <a class="card" href="/admin/users.php" style="color:inherit;">
            <h3><i class="bi bi-people"></i> Users</h3>
            <p class="muted">Manage accounts, roles, and access.</p>
        </a>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
