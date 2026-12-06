<?php
/**
 * Video lesson renderer. Expects $lesson, $content, $course.
 *
 * The lesson is marked complete when a self-hosted video finishes playing.
 * It may carry a WebVTT caption track.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$embedMedia = \Lms\MediaService::getById((int) ($content['media_id'] ?? 0));
$isFileVideo = $embedMedia !== null && $embedMedia['kind'] === 'video';

$captionMedia = \Lms\MediaService::getById((int) ($content['captions_media_id'] ?? 0));
$hasCaptions  = $isFileVideo && $captionMedia !== null && $captionMedia['kind'] === 'caption';
if ($hasCaptions) {
    // Re-validated so stored content cannot put an arbitrary tag in srclang.
    $captionLang  = \Lms\MediaService::captionLanguage((string) ($content['captions_lang'] ?? 'en'));
    $captionLabel = trim((string) ($content['captions_label'] ?? ''));
    $captionsOnByDefault = !empty($content['captions_default']);
    $embedTracks = [[
        'src'     => mediaUrl($captionMedia),
        // for the Cast button
        'id'      => \Lms\MediaService::publicId($captionMedia),
        'lang'    => $captionLang,
        'label'   => $captionLabel !== '' ? $captionLabel : \Lms\MediaService::CAPTION_LANGUAGES[$captionLang],
        'default' => $captionsOnByDefault,
    ]];
}

echo '<div id="videoLessonWrap">';
if ($isFileVideo) {
    require APP_ROOT . '/includes/partials/media-embed.php';
} elseif (!empty($content['url'])) {
    echo '<p><a href="' . e((string) $content['url']) . '" target="_blank" rel="noopener">Open the video</a></p>';
} else {
    echo '<div class="alert alert-info">No video has been added to this lesson yet.</div>';
}
echo '</div>';

// Caption switch: starts in the author's chosen state; the learner's own
// choice then sticks in this browser.
if ($hasCaptions):
?>
    <p style="margin:8px 0 0;">
        <button type="button" class="btn btn-sm btn-secondary" id="videoCcToggle"
                aria-pressed="<?= $captionsOnByDefault ? 'true' : 'false' ?>">
            <i class="bi bi-badge-cc"></i> Captions: <?= $captionsOnByDefault ? 'On' : 'Off' ?>
        </button>
    </p>
    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var video  = document.querySelector('#videoLessonWrap video');
            var button = document.getElementById('videoCcToggle');
            if (!video || !button) { return; }

            // Lesson default, overridden by the learner's own saved choice.
            var KEY     = 'lms.captions';
            var on      = <?= $captionsOnByDefault ? 'true' : 'false' ?>;
            var stored  = null;
            try { stored = window.localStorage.getItem(KEY); } catch (e) { stored = null; }
            if (stored !== null) { on = stored === '1'; }

            function apply() {
                var tracks = video.textTracks || [];
                for (var i = 0; i < tracks.length; i++) {
                    if (tracks[i].kind === 'captions' || tracks[i].kind === 'subtitles') {
                        tracks[i].mode = on ? 'showing' : 'hidden';
                    }
                }
                button.setAttribute('aria-pressed', on ? 'true' : 'false');
                button.innerHTML = '<i class="bi bi-badge-cc"></i> Captions: ' + (on ? 'On' : 'Off');
            }

            button.addEventListener('click', function () {
                on = !on;
                try { window.localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
                apply();
            });

            // Tracks can arrive late and the built-in controls can change a mode, so re-apply on metadata.
            apply();
            video.addEventListener('loadedmetadata', apply);
        })();
    </script>
<?php
endif;

if (!empty($content['caption'])) {
    echo '<p class="muted">' . nl2br(e((string) $content['caption'])) . '</p>';
}

// Written notes under the player, handled the same way as a text lesson.
$videoBody = (string) ($content['body'] ?? '');
if (trim($videoBody) !== '') {
    if (($content['format'] ?? '') === 'html') {
        $videoHtml = \Lms\HtmlSanitizer::clean($videoBody);
        $glossaryUsed = $glossaryUsed ?? [];
        $videoHtml = \Lms\GlossaryService::annotate($videoHtml, $course, $glossaryUsed);
        if (str_contains($videoHtml, '[[trylab]]')) {
            $videoHtml = str_replace(
                '[[trylab]]',
                !empty($content['lab']['enabled'])
                    ? '<p class="trylab-wrap">' . labLaunchButton((int) $lesson['id']) . '</p>'
                    : '',
                $videoHtml
            );
        }
        if (str_contains($videoHtml, '[[downloads]]')) {
            $videoHtml = str_replace('[[downloads]]', labDownloadsHtml($lesson), $videoHtml);
        }
        if (str_contains($videoHtml, '[[excelonline]]')) {
            $videoHtml = str_replace('[[excelonline]]', excelOnlineHtml(), $videoHtml);
        }
        echo '<div class="lesson-text">' . $videoHtml . '</div>';
    } else {
        echo '<div class="lesson-text">' . nl2br(e($videoBody)) . '</div>';
    }
}

// Attachments are not rendered here: the lesson viewer appends the Downloads
// strip for every lesson type.

// Auto-complete on playback end, for a learner on a self-hosted video only.
if ($isFileVideo && empty($canManage) && empty($lessonCompleted)):
?>
    <form id="videoCompleteForm" method="post" action="<?= e(lessonUrl($lessonId)) ?>" style="display:none;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="complete">
        <input type="hidden" name="stay" value="1">
    </form>
    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var video = document.querySelector('#videoLessonWrap video');
            var form  = document.getElementById('videoCompleteForm');
            if (!video || !form) { return; }
            var done = false;
            video.addEventListener('ended', function () {
                if (done) { return; }
                done = true;          // submit once; reloads showing the completed state
                form.submit();
            });
        })();
    </script>
<?php endif; ?>
