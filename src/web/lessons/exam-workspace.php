<?php
/**
 * Full-screen RHEL exam workspace: noVNC console, task list, countdown and
 * Grade / End controls. Needs an active attempt owned by the signed-in user.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\RhelExamService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null || (string) $lesson['lesson_type'] !== 'rhel_exam') {
    http_response_code(404);
    exit('Exam not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this exam.');
}

$assignment = RhelExamService::currentAssignment($uid, (int) $lesson['id']);
if ($assignment !== null && RhelExamService::timeUp($assignment)) {
    // Past the final-grade grace the attempt closes here; inside it the page still grades.
    RhelExamService::sweep();
    $assignment = RhelExamService::currentAssignment($uid, (int) $lesson['id']);
}
if ($assignment === null) {
    // No active attempt: back to the briefing.
    redirect(lessonUrl($lesson));
}

$def        = RhelExamService::examDef((string) $assignment['exam_id']);
$console     = RhelExamService::console($uid, (int) $lesson['id']); // may be null if VM still booting
$secondsLeft = (int) (RhelExamService::secondsLeft($assignment) ?? 0);
$lessonBack  = lessonUrl($lesson);

$nonce = cspNonce();
$cfg = [
    'novncBase'   => '/assets/js/novnc',
    'ws'          => $console === null ? null : [
        'ticket'    => (string) $console['ticket'],
        'port'      => (string) $console['port'],
        'vncticket' => (string) $console['vncticket'],
    ],
    'secondsLeft' => $secondsLeft,
    'passPercent' => (int) ($def['pass_percent'] ?? 70),
    'csrf'        => csrfToken(),
    'lessonTok'   => LessonService::publicId($lesson),
    'attemptId'   => (int) $assignment['id'], // for per-attempt checkbox persistence
    'backUrl'     => $lessonBack,
    'endpoints'   => ['grade' => '/lessons/exam-grade.php', 'end' => '/lessons/exam-end.php',
                      'status' => '/lessons/exam-status.php'],
];
$cfgJson = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e((string) ($def['title'] ?? 'RHEL Exam')) ?> — workspace</title>
<style nonce="<?= e($nonce) ?>">
  html,body{margin:0;height:100%;background:#0E0E0E;color:#eee;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
  #ex{display:flex;flex-direction:column;height:100vh}
  #exbar{display:flex;align-items:center;gap:.75rem;padding:.5rem .8rem;background:#161616;border-bottom:1px solid #2a2a2a}
  #exbar .title{font-weight:600}
  #exbar .grow{flex:1}
  #timer{font-variant-numeric:tabular-nums;font-weight:700;font-size:1.05rem;padding:.15rem .5rem;border-radius:4px;background:#232323}
  #timer.warn{background:#5a1a00;color:#ffb37a}
  #timer.crit{background:#5a0000;color:#ff8a8a}
  #exbar button{border:1px solid #3a3a3a;border-radius:5px;padding:.35rem .8rem;cursor:pointer;font-size:.85rem;color:#eee;background:#232323}
  #exbar button:hover{background:#2e2e2e}
  #exbar button.grade{background:#0b6; border-color:#0b6; color:#022}
  #exbar button.end{background:#3a1010;border-color:#5a2020}
  #exbar #cstat{font-size:.8rem;color:#9a9a9a}
  #exbody{flex:1;min-height:0;display:flex}
  #screen{flex:1;min-height:0;background:#000}
  #side{width:360px;max-width:42vw;overflow:auto;background:#131313;border-left:1px solid #2a2a2a;padding:.8rem}
  #side h3{margin:.2rem 0 .6rem;font-size:.95rem;color:#bbb;text-transform:uppercase;letter-spacing:.03em}
  .task{border:1px solid #2a2a2a;border-radius:6px;padding:.6rem .7rem;margin-bottom:.6rem;background:#181818}
  .task .th{display:flex;justify-content:space-between;gap:.5rem;align-items:baseline}
  #creds{font-size:.82rem;color:#cfcfcf;background:#101820;border:1px solid #22303a;border-radius:6px;padding:.5rem .6rem;margin-bottom:.7rem}
  #creds code{background:#000;padding:.05rem .3rem;border-radius:3px;color:#8fdca8}
  .task .tt{font-weight:600;display:flex;align-items:center;gap:.45rem;cursor:pointer}
  .task .tick{accent-color:#0bb673;width:1rem;height:1rem;flex:none}
  .task.done{opacity:.7}
  .task.done .tt{text-decoration:line-through;text-decoration-color:#0bb673}
  .task .pts{color:#9a9a9a;font-size:.8rem;white-space:nowrap}
  .task .ti{margin-top:.35rem;font-size:.88rem;color:#cfcfcf;line-height:1.4}
  .task.pass{border-color:#1c6}
  .task.fail{border-color:#a33}
  .task .res{font-size:.78rem;font-weight:700;margin-top:.35rem}
  .task.pass .res{color:#3dd68c}
  .task.fail .res{color:#ff8a8a}
  #score{display:none;border:1px solid #2a2a2a;border-radius:6px;padding:.7rem;margin-bottom:.8rem;background:#101820}
  #score .big{font-size:1.6rem;font-weight:800}
  #score .verdict.pass{color:#3dd68c}
  #score .verdict.fail{color:#ff8a8a}
  #overlay{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:20}
  #overlay .card{background:#1b1b1b;border:1px solid #333;border-radius:10px;padding:1.3rem 1.5rem;max-width:420px;text-align:center}
  #overlay button{margin:.4rem;padding:.5rem 1rem;border-radius:6px;cursor:pointer}
  .muted{color:#8a8a8a;font-size:.82rem}
  @media (max-width:760px){
    #exbar{flex-wrap:wrap;gap:.4rem .5rem}
    #exbar .title{flex:1 1 100%}
    #exbar .grow{display:none}
    #exbar button{padding:.3rem .55rem}
  }
</style>
</head>
<body>
<div id="ex">
  <div id="exbar">
    <span class="title"><?= e((string) ($def['title'] ?? 'RHEL Exam')) ?></span>
    <span id="cstat" role="status">console: connecting…</span>
    <button id="cretry" type="button" hidden>Retry console</button>
    <span class="grow"></span>
    <span id="timer" title="Time remaining">--:--</span>
    <button id="cad" title="Send Ctrl-Alt-Del to the VM">Ctrl-Alt-Del</button>
    <button id="grade" class="grade">Grade exam</button>
    <button id="end" class="end">End &amp; release</button>
  </div>
  <div id="exbody">
    <div id="screen"></div>
    <div id="side">
      <div id="creds">Log in on the console as
        <code><?= e(RhelExamService::CONSOLE_USER) ?></code> /
        <code><?= e(RhelExamService::consolePass() ?: RhelExamService::CONSOLE_PASS_UNSET) ?></code>
        <span class="muted">(has sudo)</span></div>
      <div id="score">
        <div class="big"><span id="scorePct">–</span>%
          <span class="verdict" id="scoreVerdict"></span></div>
        <div class="muted"><span id="scoreEarned">0</span> / <span id="scoreTotal">0</span> points ·
          need <?= (int) ($def['pass_percent'] ?? 70) ?>% · graded after a reboot</div>
      </div>
      <h3>Tasks<?= $def ? ' (' . (int) $def['task_count'] . ')' : '' ?></h3>
      <?php if ($def && !empty($def['tasks'])): ?>
        <?php foreach ($def['tasks'] as $t): ?>
          <div class="task" data-task="<?= e((string) $t['id']) ?>">
            <div class="th">
              <label class="tt"><input type="checkbox" class="tick"> <?= e((string) $t['title']) ?></label>
              <span class="pts"><?= (int) $t['points'] ?> pts</span>
            </div>
            <div class="ti"><?= e((string) $t['instructions']) ?></div>
            <div class="res"></div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <p class="muted">Task list unavailable.</p>
      <?php endif; ?>
    </div>
  </div>
</div>

<div id="overlay"><div class="card" id="overlayCard"></div></div>

<script type="module" nonce="<?= e($nonce) ?>">
  window.__EXAM__ = <?= $cfgJson ?>;
</script>
<script type="module" nonce="<?= e($nonce) ?>" src="<?= e(asset('/assets/js/exam-workspace.js')) ?>"></script>
</body>
</html>
