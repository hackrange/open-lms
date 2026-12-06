<?php
/**
 * Assessment take form. Expects $lesson, $content, $questions.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AssessmentService;

$lessonId  = (int) $lesson['id'];
$allowFile = $lesson['lesson_type'] === 'assignment' && !empty($content['allow_file']);
$isSurvey  = (string) $lesson['lesson_type'] === 'survey';
$onePer    = !empty($content['one_per_page']) && count($questions) > 1;

// Answers are keyed by id, so shuffling changes display order only. The order
// is fixed per learner and attempt, so a reload or a resume shows the same one.
if (!empty($content['shuffle'])) {
    $shuffleUser    = (int) (currentUser()['id'] ?? 0);
    $shuffleAttempt = isset($activeSubmissionId)
        ? (int) (AssessmentService::getSubmission((int) $activeSubmissionId)['attempt_no'] ?? 0)
        : AssessmentService::attemptsUsed($lessonId, $shuffleUser) + 1;
    $shuffler = new \Random\Randomizer(new \Random\Engine\Mt19937(
        crc32('shuffle:' . $lessonId . ':' . $shuffleUser . ':' . $shuffleAttempt)
    ));
    $questions = $shuffler->shuffleArray($questions);
    foreach ($questions as &$shuffleQ) {
        if (!empty($shuffleQ['options'])) {
            $shuffleQ['options'] = $shuffler->shuffleArray($shuffleQ['options']);
        }
    }
    unset($shuffleQ);
}

// Pre-fill saved answers when resuming an open attempt.
$draftChoice = []; // question id => [option ids]
$draftText   = []; // question id => saved text
if (isset($activeSubmissionId)) {
    foreach (AssessmentService::answers((int) $activeSubmissionId) as $a) {
        $qid = (int) $a['question_id'];
        if (($a['selected_option_ids'] ?? '') !== '') {
            $draftChoice[$qid] = array_filter(array_map('intval', explode(',', (string) $a['selected_option_ids'])));
        } elseif (($a['answer_text'] ?? null) !== null) {
            $draftText[$qid] = (string) $a['answer_text'];
        }
    }
} elseif (!empty($retryAnswers) && is_array($retryAnswers)) {
    // Answers typed into a submission that was refused.
    foreach ($retryAnswers as $qid => $val) {
        if (is_array($val)) {
            $draftChoice[(int) $qid] = array_map('intval', $val);
        } elseif (is_scalar($val)) {
            $draftChoice[(int) $qid] = [(int) $val];
            $draftText[(int) $qid]   = (string) $val;
        }
    }
}
?>
<?php if ($isSurvey && trim((string) ($content['description'] ?? '')) !== ''): ?>
    <p><?= nl2br(e(trim((string) $content['description']))) ?></p>
<?php endif; ?>
<form id="assessment-form" method="post" action="/lessons/assessment-submit.php?c=<?= e($lessonToken) ?>" enctype="multipart/form-data">
    <?= csrfField() ?>
    <?php if (isset($activeSubmissionId)): ?>
        <input type="hidden" name="submission_id" value="<?= e((string) $activeSubmissionId) ?>">
    <?php endif; ?>
    <?php if (isset($deadlineTs) && $deadlineTs !== null): ?>
        <div id="exam-timer" class="alert alert-info" style="font-weight:bold;">Time remaining: &hellip;</div>
    <?php endif; ?>
    <?php foreach ($questions as $i => $q): ?>
        <?php
        $qid = (int) $q['id']; $qtype = (string) $q['qtype'];
        // "Required" applies to surveys only; graded questions may be left blank.
        $req     = $isSurvey && (int) ($q['required'] ?? 1) === 1;
        $reqAttr = $req ? ' required' : '';
        ?>
        <div class="assess-q" style="margin-bottom:18px; padding-bottom:12px; border-bottom:1px solid var(--border);">
            <p><strong>Q<?= e((string) ($i + 1)) ?>.</strong> <?= nl2br(e((string) $q['prompt'])) ?>
                <?php if ($isSurvey): ?>
                    <?php if ($req): ?><span style="color:var(--brand);" title="Required">*</span><?php else: ?><span class="muted" style="font-size:0.8rem;">(optional)</span><?php endif; ?>
                <?php else: ?>
                    <span class="muted" style="font-size:0.8rem;">(<?= e((string) $q['points']) ?> pts)</span>
                <?php endif; ?>
            </p>

            <?php if (in_array($qtype, ['single_choice', 'true_false'], true)): ?>
                <?php foreach ($q['options'] as $o): ?>
                    <label style="display:block; font-weight:normal;">
                        <input type="radio" name="q[<?= e((string) $qid) ?>]" value="<?= e((string) $o['id']) ?>"<?= $reqAttr ?>
                            <?= in_array((int) $o['id'], $draftChoice[$qid] ?? [], true) ? 'checked' : '' ?>>
                        <?= e((string) $o['label']) ?>
                    </label>
                <?php endforeach; ?>

            <?php elseif ($qtype === 'multiple_choice'): ?>
                <?php foreach ($q['options'] as $o): ?>
                    <label style="display:block; font-weight:normal;">
                        <input type="checkbox" name="q[<?= e((string) $qid) ?>][]" value="<?= e((string) $o['id']) ?>"
                            <?= in_array((int) $o['id'], $draftChoice[$qid] ?? [], true) ? 'checked' : '' ?>>
                        <?= e((string) $o['label']) ?>
                    </label>
                <?php endforeach; ?>

            <?php elseif ($qtype === 'short_text'): ?>
                <input class="form-control" type="text" name="q[<?= e((string) $qid) ?>]" style="max-width:420px;"<?= $reqAttr ?>
                       value="<?= e($draftText[$qid] ?? '') ?>">

            <?php else: /* essay */ ?>
                <textarea class="form-control" name="q[<?= e((string) $qid) ?>]" rows="6"<?= $reqAttr ?>><?= e($draftText[$qid] ?? '') ?></textarea>
                <?php if ($allowFile): ?>
                    <div style="margin-top:8px;">
                        <label>Attach a file (optional)</label>
                        <input class="form-control" type="file" name="file[<?= e((string) $qid) ?>]">
                        <span class="muted" style="font-size:0.85rem;">One file, up to 25 MB: PDF, Word, Excel, image, text, CSV or ZIP.</span>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php if ($onePer): ?>
        <div id="assessNav" style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
            <button class="btn btn-secondary" type="button" id="assessPrev"><i class="bi bi-arrow-left"></i> Previous</button>
            <span class="muted" id="assessCounter"></span>
            <button class="btn" type="button" id="assessNext">Next <i class="bi bi-arrow-right"></i></button>
            <button class="btn" type="submit" id="assessSubmit" style="display:none;"><i class="bi bi-send"></i> Submit</button>
        </div>
    <?php else: ?>
        <button class="btn" type="submit"><i class="bi bi-send"></i> Submit</button>
    <?php endif; ?>
</form>
<?php if ($onePer): ?>
<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var qs = Array.prototype.slice.call(document.querySelectorAll('#assessment-form .assess-q'));
    if (qs.length < 2) { return; }
    var prev = document.getElementById('assessPrev');
    var next = document.getElementById('assessNext');
    var submit = document.getElementById('assessSubmit');
    var counter = document.getElementById('assessCounter');
    var i = 0;
    function show(n) {
        i = Math.max(0, Math.min(qs.length - 1, n));
        qs.forEach(function (el, idx) { el.style.display = idx === i ? '' : 'none'; });
        prev.style.visibility = i === 0 ? 'hidden' : 'visible';
        var last = i === qs.length - 1;
        next.style.display   = last ? 'none' : '';
        submit.style.display = last ? '' : 'none';
        counter.textContent = 'Question ' + (i + 1) + ' of ' + qs.length;
    }
    prev.addEventListener('click', function () { show(i - 1); });
    next.addEventListener('click', function () { show(i + 1); });
    show(0);
})();
</script>
<?php endif; ?>
<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var form = document.getElementById('assessment-form');
    if (!form) { return; }
    // Another tab may have replaced the session's token since this page loaded.
    window.lmsFreshToken = function () {
        var opts = { credentials: 'same-origin' };
        if (window.AbortSignal && AbortSignal.timeout) { opts.signal = AbortSignal.timeout(4000); }
        return fetch('/heartbeat.php', opts)
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                var field = form.querySelector('input[name="csrf_token"]');
                if (data && data.token && field) { field.value = data.token; }
            })
            .catch(function () { /* submit with the token we have */ });
    };
    var fresh = false, pending = false, sent = false;
    form.addEventListener('submit', function (ev) {
        if (fresh && !sent) {
            sent = true;
            // Lets the learner try again if the request never reaches the server.
            setTimeout(function () { fresh = false; pending = false; sent = false; }, 10000);
            return;
        }
        ev.preventDefault();
        if (pending || sent) { return; }
        pending = true;
        var by = ev.submitter;
        window.lmsFreshToken().then(function () {
            fresh = true;
            if (form.requestSubmit) { form.requestSubmit(by && by.form === form ? by : undefined); } else { form.submit(); }
        });
    });
})();
</script>
<?php if (isset($deadlineTs) && $deadlineTs !== null): ?>
<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var form = document.getElementById('assessment-form');
    var el = document.getElementById('exam-timer');
    if (!form || !el) { return; }

    // Autosave answers to the open attempt; the server grades whatever was saved.
    var saveUrl = '/lessons/assessment-save.php?c=<?= e($lessonToken) ?>';
    function save(useBeacon, retried) {
        try {
            var fd = new FormData(form);
            if (useBeacon && navigator.sendBeacon) {
                navigator.sendBeacon(saveUrl, fd);
            } else {
                fetch(saveUrl, { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true })
                    .then(function (r) {
                        if (r.status === 403 && !retried) { return window.lmsFreshToken().then(function () { save(false, true); }); }
                    }).catch(function () { /* the next save tries again */ });
            }
        } catch (e) { /* best effort */ }
    }
    var debounce;
    form.addEventListener('input', function () {
        clearTimeout(debounce);
        debounce = setTimeout(function () { save(false); }, 1500);
    });
    setInterval(function () { save(false); }, 15000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') { save(true); }
    });
    window.addEventListener('pagehide', function () { save(true); });

    var deadline = <?= (int) $deadlineTs ?> * 1000;
    var submitted = false;
    function tick() {
        var ms = deadline - Date.now();
        if (ms <= 0) {
            el.textContent = 'Time is up. Submitting…';
            if (!submitted) { submitted = true; if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); } }
            return;
        }
        var total = Math.floor(ms / 1000);
        var m = Math.floor(total / 60);
        var s = total % 60;
        el.textContent = 'Time remaining: ' + m + ':' + (s < 10 ? '0' : '') + s;
        setTimeout(tick, 250);
    }
    tick();
})();
</script>
<?php endif; ?>
