<?php
/**
 * RHEL performance-exam lesson renderer: the briefing and a Start/Resume
 * control. Expects $lesson, $content, $course, $canManage.
 *
 * Author: Tim Rice
 */

use Lms\LessonService;
use Lms\PveBrokerClient;
use Lms\RhelExamService;

/** @var array $lesson @var array $content @var array|null $course @var bool $canManage */

$examUid   = (int) (currentUser()['id'] ?? 0);
$lessonTok = LessonService::publicId($lesson);
$examId    = RhelExamService::examId($content);
$def       = $examId !== '' ? RhelExamService::examDef($examId) : null;
$current   = $examUid > 0 ? RhelExamService::currentAssignment($examUid, (int) $lesson['id']) : null;
$last      = $examUid > 0 ? RhelExamService::lastFinished($examUid, (int) $lesson['id']) : null;
$wsUrl     = '/lessons/exam-workspace.php?c=' . urlencode($lessonTok);
?>
<div class="rhel-exam-intro">
  <?php if (!empty($content['instructions'])): ?>
    <div class="mb-3">
      <?= ($content['instructions_format'] ?? '') === 'html'
            ? \Lms\HtmlSanitizer::clean((string) $content['instructions'])
            : nl2br(e((string) $content['instructions'])) ?>
    </div>
  <?php endif; ?>

  <?php if ($canManage): ?>
    <p><a class="btn btn-secondary" href="/lessons/gradebook.php?c=<?= e($lessonTok) ?>">
      <i class="bi bi-table"></i> Exam results</a></p>
  <?php endif; ?>

  <?php if ($examId === ''): ?>
    <div class="alert alert-warning">
      <i class="bi bi-exclamation-triangle"></i>
      This exam lesson has no exam assigned yet<?= $canManage ? ' — set an <code>exam_id</code> in the lesson content.' : '.' ?>
    </div>
  <?php elseif ($def === null): ?>
    <div class="alert alert-danger">
      <i class="bi bi-plug"></i>
      The exam service is not responding right now. Nothing you have already completed is lost.
      Please try again in a few minutes, and let your instructor know if it keeps happening.
    </div>
    <?php if ($canManage): ?>
      <?php
        // Staff see the actual fault. Costs one extra health call.
        $fault = PveBrokerClient::primaryFault();
      ?>
      <div class="alert alert-warning" style="font-size:.9rem">
        <i class="bi bi-tools"></i> <strong>Staff only:</strong>
        <?= e($fault ?? 'The broker answered, so exam "' . $examId . '" is likely missing from its exams directory.') ?>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <div class="card" style="max-width:720px">
      <div class="card-body">
        <h4 class="card-title"><i class="bi bi-hdd-network"></i> <?= e((string) $def['title']) ?></h4>
        <?php if (!empty($def['description'])): ?>
          <p class="text-muted"><?= e((string) $def['description']) ?></p>
        <?php endif; ?>
        <ul class="list-inline" style="display:flex;gap:1.5rem;flex-wrap:wrap;margin:1rem 0">
          <li><strong><?= RhelExamService::limitMinutes($def) ?></strong> min</li>
          <li><strong><?= (int) $def['task_count'] ?></strong> tasks</li>
          <li><strong><?= (int) $def['points_total'] ?></strong> points</li>
          <li><strong><?= (int) $def['pass_percent'] ?>%</strong> to pass</li>
        </ul>
        <div class="alert alert-info" style="font-size:.9rem">
          <i class="bi bi-info-circle"></i> This is a hands-on exam on a dedicated Red Hat VM, delivered the way
          the real exam is: an <strong>isolated system with no internet browsing</strong>, and the machine is
          <strong>rebooted before grading</strong>, so only changes that persist across a reboot count. Package
          installs work from a local repository.
        </div>

        <?php // No starting or resuming from a phone: starting would spend
              // an attempt on a clock nobody could beat. ?>
        <?php if (\Lms\Device::isPhone()): ?>
          <?php require APP_ROOT . '/includes/partials/lab-phone-notice.php'; ?>
        <?php elseif ($current !== null): ?>
          <?php $left = RhelExamService::secondsLeft($current); ?>
          <a class="btn btn-primary btn-lg" href="<?= e($wsUrl) ?>">
            <i class="bi bi-box-arrow-in-right"></i> Resume exam
          </a>
          <?php if ($left !== null): ?>
            <span class="text-muted" style="margin-left:.75rem">
              <?= (int) floor($left / 60) ?> min remaining
            </span>
          <?php endif; ?>
        <?php else: ?>
          <?php if ($last !== null): ?>
            <div class="mb-2">
              Last attempt:
              <strong><?= (int) $last['score_percent'] ?>%</strong>
              <span class="badge bg-<?= !empty($last['passed']) ? 'success' : 'secondary' ?>">
                <?= !empty($last['passed']) ? 'PASSED' : 'not passed' ?>
              </span>
            </div>
          <?php endif; ?>
          <form method="post" action="/lessons/exam-start.php">
            <?= csrfField() ?>
            <input type="hidden" name="c" value="<?= e($lessonTok) ?>">
            <button type="submit" class="btn btn-primary btn-lg">
              <i class="bi bi-play-fill"></i> <?= $last !== null ? 'Start a new attempt' : 'Start exam' ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</div>
