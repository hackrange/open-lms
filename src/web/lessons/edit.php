<?php
/**
 * Lesson editor: type-specific fields, media upload or pick. Media is attached
 * through lesson_assets so the media access check stays authoritative.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\LessonService;
use Lms\MediaService;
use Lms\HtmlSanitizer;
use Lms\Encryption;
use Lms\GuacamoleService;
use Lms\LabNetRuleService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to edit this lesson.');
}

$lessonToken = LessonService::publicId($lesson);
$type    = (string) $lesson['lesson_type'];
$content = LessonService::content($lesson);
MediaService::syncLessonRefs((int) $lesson['id'], (string) ($lesson['content'] ?? ''));
$error   = '';
$success = '';

$isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A POST larger than post_max_size arrives with empty $_POST.
    if ($isAjax && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        header('Content-Type: application/json');
        http_response_code(413);
        echo json_encode(['status' => 'error', 'message' => 'That file exceeds the maximum allowed upload size.']);
        exit;
    }
    if ($isAjax) {
        // Non-consuming so a retry with the same page token still works.
        if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Your session token expired. Refresh the page and try again.']);
            exit;
        }
    } else {
        // Non-consuming here too: the editor is a long-lived page with one token.
        Security::requireCsrf(false);
    }
    $title  = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : (string) $lesson['title'];
    $status = (string) ($_POST['status'] ?? 'draft');
    $newContent = $content;
    $mediaIds = [];

    // Media id from a new upload, the picker, or the stored value.
    $resolveSingle = static function () use ($uid, &$error, $content): ?int {
        if (!empty($_FILES['media_file']['name'])) {
            $r = MediaService::upload($uid, $_FILES['media_file']);
            if ($r['status'] === 'ok') {
                return $r['id'];
            }
            $error = $r['message'];
            return null;
        }
        $sel = (int) ($_POST['media_id'] ?? 0);
        // Object-level check: only media the actor owns or their courses hold.
        if ($sel > 0 && !MediaService::exists($sel)) {
            $error = 'That file is no longer in the media library. Pick another one, or upload it again.';
            $sel = 0;
        } elseif ($sel > 0 && !MediaService::canAttach($uid, $sel)) {
            $error = 'You can only attach media you uploaded or that belongs to your courses.';
            $sel = 0;
        }
        return $sel > 0 ? $sel : (int) ($content['media_id'] ?? 0);
    };

    // Caption track: new .vtt upload, picked asset, stored value, or 0 on remove.
    $resolveCaption = static function () use ($uid, &$error, $content): int {
        if (!empty($_POST['captions_remove'])) {
            return 0;
        }
        if (!empty($_FILES['captions_file']['name'])) {
            $r = MediaService::upload($uid, $_FILES['captions_file'], null, ['caption']);
            if ($r['status'] === 'ok') {
                return $r['id'];
            }
            $error = $r['message'];
            return (int) ($content['captions_media_id'] ?? 0);
        }
        $sel = (int) ($_POST['captions_media_id'] ?? 0);
        if ($sel > 0 && !MediaService::exists($sel)) {
            $error = 'That caption track is no longer in the media library. Pick another one, or upload it again.';
            $sel = 0;
        } elseif ($sel > 0 && !MediaService::canAttach($uid, $sel)) {
            $error = 'You can only attach captions you uploaded or that belong to your courses.';
            $sel = 0;
        }
        return $sel > 0 ? $sel : (int) ($content['captions_media_id'] ?? 0);
    };

    switch ($type) {
        case 'text':
            // Stored as sanitized HTML.
            $newContent = [
                'body'   => HtmlSanitizer::clean((string) ($_POST['body'] ?? '')),
                'format' => 'html',
            ];
            break;

        case 'video':
            $mid = $resolveSingle();
            $capId = $resolveCaption();
            // Allow-listed language tag.
            $capLang = MediaService::captionLanguage((string) ($_POST['captions_lang'] ?? ''));
            // A blank label takes the language's name.
            $capLabel = trim((string) ($_POST['captions_label'] ?? ''));
            if ($capLabel === '') {
                $capLabel = MediaService::CAPTION_LANGUAGES[$capLang];
            }
            $newContent = [
                'media_id' => $mid,
                // http(s) only; never javascript: or data:.
                'url'      => preg_match('#^https?://#i', trim((string) ($_POST['url'] ?? ''))) ? trim((string) $_POST['url']) : '',
                'caption'  => (string) ($_POST['caption'] ?? ''),
                'captions_media_id' => $capId,
                'captions_default'  => !empty($_POST['captions_default']),
                'captions_lang'     => $capLang !== '' ? $capLang : 'en',
                'captions_label'    => mb_substr($capLabel, 0, 60),
                // Rich notes under the player, sanitized like a text lesson.
                'body'     => HtmlSanitizer::clean((string) ($_POST['body'] ?? '')),
                'format'   => 'html',
            ];
            if ($mid) { $mediaIds[] = $mid; }
            if ($capId) { $mediaIds[] = $capId; }
            break;

        case 'audio':
            $mid = $resolveSingle();
            $newContent = ['media_id' => $mid, 'caption' => (string) ($_POST['caption'] ?? '')];
            if ($mid) { $mediaIds[] = $mid; }
            break;

        case 'pdf':
        case 'presentation':
            $mid = $resolveSingle();
            $newContent = ['media_id' => $mid];
            if ($mid) { $mediaIds[] = $mid; }
            break;

        case 'download':
            $mid = $resolveSingle();
            $newContent = ['media_id' => $mid, 'note' => (string) ($_POST['note'] ?? '')];
            if ($mid) { $mediaIds[] = $mid; }
            break;

        case 'multimedia':
            $ids = [];
            // Only media the actor may attach.
            foreach ((array) ($_POST['existing_media'] ?? []) as $eid) {
                if ((int) $eid > 0 && MediaService::canAttach($uid, (int) $eid)) { $ids[] = (int) $eid; }
            }
            if (!empty($_FILES['media_files']['name'][0])) {
                $count = count($_FILES['media_files']['name']);
                for ($i = 0; $i < $count; $i++) {
                    $file = [
                        'name'     => $_FILES['media_files']['name'][$i],
                        'type'     => $_FILES['media_files']['type'][$i],
                        'tmp_name' => $_FILES['media_files']['tmp_name'][$i],
                        'error'    => $_FILES['media_files']['error'][$i],
                        'size'     => $_FILES['media_files']['size'][$i],
                    ];
                    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                        $r = MediaService::upload($uid, $file);
                        if ($r['status'] === 'ok') { $ids[] = $r['id']; }
                    }
                }
            }
            $newContent = ['media_ids' => $ids, 'body' => (string) ($_POST['body'] ?? '')];
            $mediaIds = $ids;
            break;

        case 'quiz':
        case 'exam':
            $newContent = [
                'attempts_allowed'   => max(0, (int) ($_POST['attempts_allowed'] ?? 0)),
                'pass_score'         => max(0, min(100, (int) ($_POST['pass_score'] ?? 0))),
                'show_correct'       => !empty($_POST['show_correct']),
                // Only an Exam is timed.
                'time_limit_minutes' => $type === 'exam' ? max(0, min(600, (int) ($_POST['time_limit_minutes'] ?? 0))) : 0,
                'shuffle'            => !empty($_POST['shuffle']),
                'questions_to_ask'   => max(0, (int) ($_POST['questions_to_ask'] ?? 0)),
                'one_per_page'       => !empty($_POST['one_per_page']),
            ];
            break;

        case 'survey':
            $newContent = ['description' => (string) ($_POST['description'] ?? '')];
            break;

        case 'assignment':
            $newContent = [
                'attempts_allowed' => max(0, (int) ($_POST['attempts_allowed'] ?? 1)),
                'allow_file'       => !empty($_POST['allow_file']),
            ];
            break;

        case 'meetup':
            $newContent = [
                'provider'         => in_array($_POST['provider'] ?? '', ['zoom', 'teams', 'google', 'other'], true)
                                        ? (string) $_POST['provider'] : 'other',
                'join_url'         => preg_match('#^https?://#i', trim((string) ($_POST['join_url'] ?? ''))) ? trim((string) $_POST['join_url']) : '',
                'start_time'       => trim((string) ($_POST['start_time'] ?? '')),
                'duration_minutes' => max(0, (int) ($_POST['duration_minutes'] ?? 0)),
                'passcode'         => trim((string) ($_POST['passcode'] ?? '')),
                'instructions'     => trim((string) ($_POST['instructions'] ?? '')),
            ];
            break;

        case 'guacamole':
            // Credentials are encrypted at rest; a blank field keeps the stored
            // value, so secrets are never sent back to the browser.
            $keepOrEncrypt = static function (string $field, bool $trim) use ($content): string {
                $posted = (string) ($_POST[$field] ?? '');
                if ($trim) {
                    $posted = trim($posted);
                }
                if ($posted === '') {
                    return (string) ($content[$field] ?? '');
                }
                return Encryption::encrypt($posted);
            };
            $newContent = [
                'base_url'         => trim((string) ($_POST['base_url'] ?? '')),
                'auth_mode'        => in_array($_POST['auth_mode'] ?? '', ['none', 'profile', 'login', 'token'], true)
                                        ? (string) $_POST['auth_mode'] : 'none',
                'connection'       => trim((string) ($_POST['connection'] ?? '')),
                'instructions'        => HtmlSanitizer::clean((string) ($_POST['instructions'] ?? '')),
                'instructions_format' => 'html',
                // Account sign-on (shared Guacamole account).
                'guac_username'    => trim((string) ($_POST['guac_username'] ?? '')),
                'guac_password'    => $keepOrEncrypt('guac_password', false),
                'guac_totp_secret' => $keepOrEncrypt('guac_totp_secret', true),
                // Signed-token sign-on (guacamole-auth-json extension).
                'secret'           => $keepOrEncrypt('secret', true),
                'protocol'         => in_array($_POST['protocol'] ?? '', ['rdp', 'vnc', 'ssh', 'telnet', 'kubernetes'], true)
                                        ? (string) $_POST['protocol'] : 'ssh',
                'hostname'         => trim((string) ($_POST['hostname'] ?? '')),
                'port'             => trim((string) ($_POST['port'] ?? '')),
                'conn_username'    => trim((string) ($_POST['conn_username'] ?? '')),
                'conn_password'    => $keepOrEncrypt('conn_password', false),
            ];
            break;

        default:
            // Other types: only title and status are editable.
            break;
    }

    // Live Lab ("Try It Now"), on any lesson type. Stored under content['lab'].
    $labImages = GuacamoleService::labImages();
    // A blank backend means no lab.
    $labType = in_array($_POST['lab_type'] ?? '', ['container', 'ansible', 'vm', 'guacamole'], true)
        ? (string) $_POST['lab_type'] : '';
    if ($labType !== '') {
        $lab = [
            'enabled'      => 1,
            'ttl_minutes'  => max(1, min(240, (int) ($_POST['lab_ttl'] ?? 30))),
            'idle_minutes' => max(1, min(120, (int) ($_POST['lab_idle'] ?? 10))),
        ];
        if ($labType === 'ansible') {
            // Multi-node group: images are chosen broker-side.
            $netMode = LabNetRuleService::isValidMode((string) ($_POST['lab_net'] ?? 'none'))
                ? (string) $_POST['lab_net'] : 'none';
            $lab['type']           = 'ansible';
            $lab['nodes']          = max(1, min(4, (int) ($_POST['lab_nodes'] ?? 2)));
            $lab['net_mode']       = $netMode;
            $lab['allow_internet'] = $netMode === 'full' ? 1 : 0;
            $newContent['lab'] = $lab;
        } elseif ($labType === 'vm') {
            // Pooled Proxmox VM: pool label plus the login hint shown to the learner.
            $lab['type']        = 'vm';
            $lab['pool']        = trim((string) ($_POST['lab_pool'] ?? '')) ?: 'rocky-rhcsa';
            $loginUser = trim((string) ($_POST['lab_login_user'] ?? ''));
            $loginNote = trim((string) ($_POST['lab_login_note'] ?? ''));
            if ($loginUser !== '') { $lab['login_user'] = $loginUser; }
            if ($loginNote !== '') { $lab['login_note'] = $loginNote; }
            $newContent['lab'] = $lab;
        } elseif ($labType === 'guacamole') {
            // External machine through Guacamole with a shared account ('login' mode).
            $encKeep = static function (string $field) use ($content): string {
                $v = trim((string) ($_POST[$field] ?? ''));
                return $v === '' ? (string) ($content[$field] ?? '') : Encryption::encrypt($v);
            };
            $lab['type'] = 'guacamole';
            $newContent['base_url']         = trim((string) ($_POST['base_url'] ?? ''));
            $newContent['auth_mode']        = 'login';
            $newContent['guac_username']    = trim((string) ($_POST['guac_username'] ?? ''));
            $newContent['guac_password']    = $encKeep('guac_password');
            $newContent['guac_totp_secret'] = $encKeep('guac_totp_secret');
            $newContent['connection']       = trim((string) ($_POST['connection'] ?? ''));
            $newContent['lab'] = $lab;
        } elseif ($labType === 'container' && isset($labImages[(string) ($_POST['lab_image'] ?? '')])) {
            $netMode = LabNetRuleService::isValidMode((string) ($_POST['lab_net'] ?? 'none'))
                ? (string) $_POST['lab_net'] : 'none';
            $lab['type']           = 'container';
            // The capability profile has no form control; carry it forward or a
            // save silently drops NET_RAW from the lab.
            $prevCaps = (string) ($content['lab']['caps'] ?? '');
            if (in_array($prevCaps, ['offsec', 'netlab'], true)) {
                $lab['caps'] = $prevCaps;
            }
            $lab['image']          = (string) $_POST['lab_image'];
            $lab['protocol']       = in_array($_POST['lab_protocol'] ?? 'ssh', ['ssh', 'rdp', 'vnc'], true)
                                        ? (string) $_POST['lab_protocol'] : 'ssh';
            $lab['net_mode']       = $netMode;
            $lab['private_nets']   = !empty($_POST['lab_private_nets']) ? 1 : 0;
            // Legacy flag, kept in sync with net_mode.
            $lab['allow_internet'] = $netMode === 'full' ? 1 : 0;
            // Optional sidecar container; stored only for a known image.
            $companion = (string) ($_POST['lab_companion'] ?? '');
            if ($companion !== '' && array_key_exists($companion, GuacamoleService::labCompanions())) {
                $lab['companion_image'] = $companion;
            }
            $newContent['lab'] = $lab;
        }
    }

    // Attached files share lesson_assets with the lesson's own media, and
    // setLessonMedia rewrites the whole set, so carry kept ones forward.
    $removeAttachments = array_map('intval', (array) ($_POST['attachment_remove'] ?? []));

    // The previous primary media is not carried forward as a download.
    $previousPrimary = [(int) ($content['media_id'] ?? 0)];
    foreach ((array) ($content['media_ids'] ?? []) as $pid) {
        $previousPrimary[] = (int) $pid;
    }

    $attachmentIds = [];
    foreach (MediaService::lessonDownloads((int) $lesson['id']) as $d) {
        $did = (int) $d['id'];
        if (!in_array($did, $removeAttachments, true) && !in_array($did, $previousPrimary, true)) {
            $attachmentIds[] = $did;
        }
    }
    // Chosen from the library.
    foreach ((array) ($_POST['attachment_ids'] ?? []) as $aid) {
        if ((int) $aid > 0 && MediaService::canAttach($uid, (int) $aid)) {
            $attachmentIds[] = (int) $aid;
        }
    }
    if (!empty($_FILES['attachment_files']['name'][0])) {
        $count = count($_FILES['attachment_files']['name']);
        for ($i = 0; $i < $count; $i++) {
            if (($_FILES['attachment_files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                continue;
            }
            $r = MediaService::upload($uid, [
                'name'     => $_FILES['attachment_files']['name'][$i],
                'type'     => $_FILES['attachment_files']['type'][$i],
                'tmp_name' => $_FILES['attachment_files']['tmp_name'][$i],
                'error'    => $_FILES['attachment_files']['error'][$i],
                'size'     => $_FILES['attachment_files']['size'][$i],
            ], null, MediaService::ATTACHMENT_KINDS);
            if ($r['status'] === 'ok') {
                $attachmentIds[] = $r['id'];
            } else {
                $error = $r['message'];
            }
        }
    }
    $mediaIds = array_values(array_unique(array_merge($mediaIds, $attachmentIds)));

    if ($error === '') {
        $error = (string) LessonService::titleError($title);
    }
    if ($error === '') {
        LessonService::update((int) $lesson['id'], $title, $newContent, $status);
        MediaService::setLessonMedia((int) $lesson['id'], $mediaIds);
        $success = 'Lesson saved.';
        $lesson  = LessonService::getById((int) $lesson['id']);
        $content = LessonService::content($lesson);
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        Security::sendCsrfHeader(); // after validating, never before
        echo json_encode($error === '' ? ['status' => 'ok'] : ['status' => 'error', 'message' => $error]);
        exit;
    }

    // Redirect after a successful save so a reload cannot resubmit it. A failed
    // save renders in place to keep what the author typed.
    if ($error === '') {
        flash('notice', $success);
        redirect('/lessons/edit.php?c=' . $lessonToken, 303);
    }
}

$success = takeFlash()['notice'];

$allMedia = MediaService::listFor((int) $user['id']);

$pageTitle   = 'Edit lesson';
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';

/** Media picker options for a single-select. */
$mediaOptions = static function (int $selected) use ($allMedia): string {
    $html = '<option value="0">None</option>';
    foreach ($allMedia as $m) {
        $sel = $selected === (int) $m['id'] ? ' selected' : '';
        $html .= '<option value="' . (int) $m['id'] . '"' . $sel . '>'
               . e($m['original_name'] . ' [' . $m['kind'] . ' #' . $m['id'] . ']')
               . '</option>';
    }
    return $html;
};

/** Picker options limited to WebVTT caption tracks. */
$captionOptions = static function (int $selected) use ($user): string {
    $html = '<option value="0">None</option>';
    foreach (MediaService::listCaptions((int) $user['id']) as $m) {
        $sel = $selected === (int) $m['id'] ? ' selected' : '';
        $html .= '<option value="' . (int) $m['id'] . '"' . $sel . '>'
               . e($m['original_name'] . ' [#' . $m['id'] . ']')
               . '</option>';
    }
    return $html;
};
?>

<p class="muted">
    <a href="/courses/edit.php?c=<?= e(CourseService::publicId($course)) ?>">
        <i class="bi bi-arrow-left"></i> Back to <?= e($course['title']) ?>
    </a>
</p>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="card">
    <h3><?= e(LessonService::TYPES[$type] ?? $type) ?> lesson</h3>
    <form method="post" action="/lessons/edit.php?c=<?= e($lessonToken) ?>" enctype="multipart/form-data" id="lesson-edit-form">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="title">Title</label>
            <input class="form-control" type="text" id="title" name="title" value="<?= e($lesson['title']) ?>" required>
        </div>
        <div class="form-group">
            <label for="status">Status</label>
            <select class="form-control" id="status" name="status">
                <option value="draft" <?= $lesson['status'] === 'draft' ? 'selected' : '' ?>>Draft</option>
                <option value="published" <?= $lesson['status'] === 'published' ? 'selected' : '' ?>>Published</option>
            </select>
        </div>

        <?php if ($type === 'text'): ?>
            <div class="form-group">
                <label for="body">Content</label>
                <textarea class="form-control" id="body" name="body" rows="12" data-richtext data-lab-insert><?= e((string) ($content['body'] ?? '')) ?></textarea>
                <small class="muted">Formatting is supported. Content is sanitized on save.</small>
                <details class="muted" style="font-size:0.85rem; margin-top:6px;">
                    <summary style="cursor:pointer;">Shortcodes you can type into the content</summary>
                    <ul style="margin:6px 0; padding-left:1.2em;">
                        <li><code>[[trylab]]</code> &ndash; a "Try It Now" button that launches this lesson's live lab.
                            Enable one in the <strong>Live Lab</strong> panel below, then type this (or use the
                            "Try-It Lab" toolbar button) where you want it.</li>
                        <li><code>[[downloads]]</code> &ndash; the list of files attached to this lesson.  If you do
                            not place it, the downloads appear automatically at the end of the lesson.</li>
                    </ul>
                </details>
            </div>

        <?php elseif (in_array($type, ['video', 'audio', 'pdf', 'presentation', 'download'], true)): ?>
            <div class="form-group">
                <label for="media_file">Upload a new file</label>
                <input class="form-control" type="file" id="media_file" name="media_file">
            </div>
            <div class="form-group">
                <label for="media_id">or choose an existing file</label>
                <select class="form-control" id="media_id" name="media_id"><?= $mediaOptions((int) ($content['media_id'] ?? 0)) ?></select>
            </div>
            <?php if ($type === 'video'): ?>
                <div class="form-group">
                    <label for="url">External video link (optional)</label>
                    <input class="form-control" type="url" id="url" name="url" value="<?= e((string) ($content['url'] ?? '')) ?>">
                </div>
            <?php endif; ?>
            <?php if (in_array($type, ['video', 'audio'], true)): ?>
                <div class="form-group">
                    <label for="caption">Caption (a line of text under the player)</label>
                    <textarea class="form-control" id="caption" name="caption" rows="3"><?= e((string) ($content['caption'] ?? '')) ?></textarea>
                </div>
            <?php endif; ?>
            <?php if ($type === 'video'): ?>
                <?php $capId = (int) ($content['captions_media_id'] ?? 0); ?>
                <fieldset style="border:1px solid var(--border); border-radius:var(--radius); padding:12px; margin-bottom:16px;">
                    <legend style="padding:0 6px; font-weight:600;">Closed captions</legend>
                    <p class="muted" style="margin:0 0 10px; font-size:0.9rem;">
                        Upload a WebVTT (<code>.vtt</code>) subtitle file. Learners get a
                        <strong>CC</strong> button on the player; captions start turned off and
                        stay on for that learner once they switch them on.
                    </p>
                    <?php if ($capId > 0): ?>
                        <?php $capMedia = MediaService::getById($capId); ?>
                        <p style="margin:0 0 10px;">
                            Current track:
                            <strong><?= e((string) ($capMedia['original_name'] ?? 'caption file')) ?></strong>
                        </p>
                    <?php endif; ?>
                    <div class="form-group">
                        <label for="captions_file">Upload a caption file</label>
                        <input class="form-control" type="file" id="captions_file" name="captions_file" accept=".vtt,text/vtt">
                    </div>
                    <div class="form-group">
                        <label for="captions_media_id">or choose an existing caption file</label>
                        <select class="form-control" id="captions_media_id" name="captions_media_id"><?= $captionOptions($capId) ?></select>
                    </div>
                    <div class="form-group">
                        <label for="captions_lang">Language</label>
                        <select class="form-control" id="captions_lang" name="captions_lang">
                            <?php $capLangSel = MediaService::captionLanguage((string) ($content['captions_lang'] ?? 'en')); ?>
                            <?php foreach (MediaService::CAPTION_LANGUAGES as $tag => $langName): ?>
                                <option value="<?= e($tag) ?>"<?= $tag === $capLangSel ? ' selected' : '' ?>>
                                    <?= e($langName) ?> (<?= e($tag) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="captions_label">Track label (optional)</label>
                        <p class="muted" style="margin:0 0 6px; font-size:0.9rem;">
                            What the player's captions menu calls this track. Leave it blank to
                            use the language name.
                        </p>
                        <input class="form-control" type="text" id="captions_label" name="captions_label" maxlength="60"
                               value="<?= e((string) ($content['captions_label'] ?? '')) ?>">
                    </div>
                    <div class="form-group">
                        <label style="display:block;">
                            <input type="checkbox" name="captions_default" value="1"
                                   <?= !empty($content['captions_default']) ? 'checked' : '' ?>>
                            Turn captions on by default
                        </label>
                        <p class="muted" style="margin:4px 0 0; font-size:0.9rem;">
                            Leave this unchecked and captions start off, which is the default.
                            Either way a learner who has already set the CC button keeps their
                            own choice on this browser.
                        </p>
                    </div>
                    <?php if ($capId > 0): ?>
                        <label style="display:block;">
                            <input type="checkbox" name="captions_remove" value="1"> Remove the caption track from this lesson
                        </label>
                    <?php endif; ?>
                </fieldset>
                <div class="form-group">
                    <label for="body">Notes below the video (optional)</label>
                    <p class="muted" style="margin:0 0 6px; font-size:0.9rem;">
                        Rich text shown under the player. Use it for the commands demonstrated,
                        a worked script, or links. <code>[[downloads]]</code> places this lesson's
                        attached files; leave it out and they are listed automatically at the end.
                    </p>
                    <textarea class="form-control" id="body" name="body" rows="10" data-richtext data-lab-insert><?= e((string) ($content['body'] ?? '')) ?></textarea>
                </div>
            <?php endif; ?>
            <?php if ($type === 'download'): ?>
                <div class="form-group">
                    <label for="note">Note</label>
                    <textarea class="form-control" id="note" name="note" rows="3"><?= e((string) ($content['note'] ?? '')) ?></textarea>
                </div>
            <?php endif; ?>

        <?php elseif ($type === 'multimedia'): ?>
            <div class="form-group">
                <label for="media_files">Upload files (you can select several)</label>
                <input class="form-control" type="file" id="media_files" name="media_files[]" multiple>
            </div>
            <div class="form-group">
                <label for="existing_media">or choose existing files</label>
                <select class="form-control" id="existing_media" name="existing_media[]" multiple size="5">
                    <?php $current = (array) ($content['media_ids'] ?? []); ?>
                    <?php foreach ($allMedia as $m): ?>
                        <option value="<?= (int) $m['id'] ?>" <?= in_array((int) $m['id'], array_map('intval', $current), true) ? 'selected' : '' ?>>
                            <?= e($m['original_name'] . ' [' . $m['kind'] . ' #' . $m['id'] . ']') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="body">Text (optional)</label>
                <textarea class="form-control" id="body" name="body" rows="5"><?= e((string) ($content['body'] ?? '')) ?></textarea>
            </div>

        <?php elseif (in_array($type, ['quiz', 'exam'], true)): ?>
            <div class="card-grid">
                <div class="form-group"><label for="attempts_allowed">Attempts allowed (0 = unlimited)</label>
                    <input class="form-control" type="number" min="0" id="attempts_allowed" name="attempts_allowed"
                           value="<?= e((string) ($content['attempts_allowed'] ?? 0)) ?>"></div>
                <div class="form-group"><label for="pass_score">Pass score (percent)</label>
                    <input class="form-control" type="number" min="0" max="100" id="pass_score" name="pass_score"
                           value="<?= e((string) ($content['pass_score'] ?? 0)) ?>"></div>
                <?php if ($type === 'exam'): ?>
                <div class="form-group"><label for="time_limit_minutes">Time limit (minutes, 0 = none)</label>
                    <input class="form-control" type="number" min="0" max="600" id="time_limit_minutes" name="time_limit_minutes"
                           value="<?= e((string) ($content['time_limit_minutes'] ?? 0)) ?>"></div>
                <?php endif; ?>
                <div class="form-group"><label style="font-weight:normal; display:block; margin-top:28px;">
                    <input type="checkbox" name="show_correct" value="1" <?= !empty($content['show_correct']) ? 'checked' : '' ?>>
                    Show correct answers after submitting
                </label></div>
                <div class="form-group"><label style="font-weight:normal; display:block; margin-top:28px;">
                    <input type="checkbox" name="shuffle" value="1" <?= !empty($content['shuffle']) ? 'checked' : '' ?>>
                    Shuffle question and answer order
                </label></div>
                <div class="form-group"><label for="questions_to_ask">Questions per attempt (0 = ask all)</label>
                    <input class="form-control" type="number" min="0" id="questions_to_ask" name="questions_to_ask"
                           value="<?= e((string) ($content['questions_to_ask'] ?? 0)) ?>">
                    <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Draw a random subset of this many questions from the pool each attempt (a question bank).</p></div>
                <div class="form-group"><label style="font-weight:normal; display:block; margin-top:28px;">
                    <input type="checkbox" name="one_per_page" value="1" <?= !empty($content['one_per_page']) ? 'checked' : '' ?>>
                    Show one question at a time
                </label></div>
            </div>

        <?php elseif ($type === 'survey'): ?>
            <div class="form-group">
                <label for="description">Survey description (optional)</label>
                <textarea class="form-control" id="description" name="description" rows="3"><?= e((string) ($content['description'] ?? '')) ?></textarea>
            </div>

        <?php elseif ($type === 'assignment'): ?>
            <div class="card-grid">
                <div class="form-group"><label for="attempts_allowed">Submissions allowed (0 = unlimited)</label>
                    <input class="form-control" type="number" min="0" id="attempts_allowed" name="attempts_allowed"
                           value="<?= e((string) ($content['attempts_allowed'] ?? 1)) ?>"></div>
                <div class="form-group"><label style="font-weight:normal; display:block; margin-top:28px;">
                    <input type="checkbox" name="allow_file" value="1" <?= !empty($content['allow_file']) ? 'checked' : '' ?>>
                    Allow a file upload with the submission
                </label></div>
            </div>

        <?php elseif ($type === 'meetup'): ?>
            <div class="card-grid">
                <div class="form-group"><label for="provider">Provider</label>
                    <select class="form-control" id="provider" name="provider">
                        <?php foreach (['zoom' => 'Zoom', 'teams' => 'Microsoft Teams', 'google' => 'Google Meet', 'other' => 'Other'] as $pv => $pl): ?>
                            <option value="<?= e($pv) ?>" <?= ($content['provider'] ?? 'other') === $pv ? 'selected' : '' ?>><?= e($pl) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="form-group"><label for="start_time">Start time</label>
                    <input class="form-control" type="datetime-local" id="start_time" name="start_time"
                           value="<?= e((string) ($content['start_time'] ?? '')) ?>"></div>
                <div class="form-group"><label for="duration_minutes">Duration (minutes)</label>
                    <input class="form-control" type="number" min="0" id="duration_minutes" name="duration_minutes"
                           value="<?= e((string) ($content['duration_minutes'] ?? 60)) ?>"></div>
                <div class="form-group"><label for="passcode">Passcode (optional)</label>
                    <input class="form-control" type="text" id="passcode" name="passcode"
                           value="<?= e((string) ($content['passcode'] ?? '')) ?>"></div>
            </div>
            <div class="form-group"><label for="join_url">Join URL</label>
                <input class="form-control" type="url" id="join_url" name="join_url" placeholder="https://zoom.us/j/..."
                       value="<?= e((string) ($content['join_url'] ?? '')) ?>"></div>
            <div class="form-group"><label for="instructions">Instructions (optional)</label>
                <textarea class="form-control" id="instructions" name="instructions" rows="3"><?= e((string) ($content['instructions'] ?? '')) ?></textarea></div>

        <?php elseif ($type === 'guacamole'): ?>
            <p class="muted">Choose how learners are signed in. <strong>User profile</strong> uses each learner's own
                Guacamole account (server, login, and optional TOTP), which an administrator sets up under Users; the
                base URL and shared-account fields below are ignored in that case. The connection name, when given,
                opens that connection directly.</p>
            <div class="card-grid">
                <div class="form-group"><label for="base_url">Guacamole base URL</label>
                    <input class="form-control" type="url" id="base_url" name="base_url" placeholder="https://guac.example.com"
                           value="<?= e((string) ($content['base_url'] ?? '')) ?>"></div>
                <div class="form-group"><label for="auth_mode">Sign-on method</label>
                    <select class="form-control" id="auth_mode" name="auth_mode">
                        <?php foreach ([
                            'none'    => 'None (learner logs in)',
                            'profile' => "User profile (learner's own account)",
                            'login'   => 'Shared account (username + password)',
                            'token'   => 'Signed token (auth-json)',
                        ] as $am => $al): ?>
                            <option value="<?= e($am) ?>" <?= ($content['auth_mode'] ?? 'none') === $am ? 'selected' : '' ?>><?= e($al) ?></option>
                        <?php endforeach; ?>
                    </select></div>
            </div>

            <fieldset style="border:1px solid var(--border); border-radius:6px; padding:12px; margin-bottom:14px;">
                <legend style="font-size:0.85rem; padding:0 6px;">Shared account sign-on</legend>
                <p class="muted" style="margin-top:0;">Used when the sign-on method is <em>Shared account</em>. Every learner opens the lab through this one Guacamole account.</p>
                <div class="card-grid">
                    <div class="form-group"><label for="guac_username">Guacamole username</label>
                        <input class="form-control" type="text" id="guac_username" name="guac_username" autocomplete="off"
                               value="<?= e((string) ($content['guac_username'] ?? '')) ?>"></div>
                    <div class="form-group"><label for="guac_password">Guacamole password</label>
                        <input class="form-control" type="password" id="guac_password" name="guac_password" autocomplete="new-password"
                               placeholder="<?= !empty($content['guac_password']) ? 'Stored — leave blank to keep' : '' ?>"></div>
                    <div class="form-group"><label for="guac_totp_secret">TOTP secret (if the account uses 2FA)</label>
                        <input class="form-control" type="password" id="guac_totp_secret" name="guac_totp_secret" autocomplete="off"
                               placeholder="<?= !empty($content['guac_totp_secret']) ? 'Stored — leave blank to keep' : '' ?>"></div>
                </div>
            </fieldset>

            <fieldset style="border:1px solid var(--border); border-radius:6px; padding:12px; margin-bottom:14px;">
                <legend style="font-size:0.85rem; padding:0 6px;">Signed-token sign-on</legend>
                <p class="muted" style="margin-top:0;">Used when the sign-on method is <em>Signed token</em> and your server runs the guacamole-auth-json extension.</p>
                <div class="form-group"><label for="secret">Signing secret (128-bit hex)</label>
                    <input class="form-control" type="password" id="secret" name="secret" autocomplete="off"
                           placeholder="<?= !empty($content['secret']) ? 'Stored — leave blank to keep' : 'e.g. 4c0b569e4c96df157eee1b65dd0e4d41' ?>"></div>
                <div class="card-grid">
                    <div class="form-group"><label for="protocol">Protocol</label>
                        <select class="form-control" id="protocol" name="protocol">
                            <?php foreach (['ssh', 'rdp', 'vnc', 'telnet', 'kubernetes'] as $pr): ?>
                                <option value="<?= e($pr) ?>" <?= ($content['protocol'] ?? 'ssh') === $pr ? 'selected' : '' ?>><?= e(strtoupper($pr)) ?></option>
                            <?php endforeach; ?>
                        </select></div>
                    <div class="form-group"><label for="hostname">Host</label>
                        <input class="form-control" type="text" id="hostname" name="hostname"
                               value="<?= e((string) ($content['hostname'] ?? '')) ?>"></div>
                    <div class="form-group"><label for="port">Port</label>
                        <input class="form-control" type="text" id="port" name="port"
                               value="<?= e((string) ($content['port'] ?? '')) ?>"></div>
                    <div class="form-group"><label for="conn_username">Connection username</label>
                        <input class="form-control" type="text" id="conn_username" name="conn_username" autocomplete="off"
                               value="<?= e((string) ($content['conn_username'] ?? '')) ?>"></div>
                    <div class="form-group"><label for="conn_password">Connection password</label>
                        <input class="form-control" type="password" id="conn_password" name="conn_password" autocomplete="new-password"
                               placeholder="<?= !empty($content['conn_password']) ? 'Stored — leave blank to keep' : '' ?>"></div>
                </div>
            </fieldset>

            <div class="card-grid">
                <div class="form-group" id="connection_field" data-connections-url="/lessons/guac-connections.php?c=<?= e($lessonToken) ?>">
                    <label for="connection">Connection (opens this connection directly for the learner)</label>
                    <select class="form-control" id="connection_select" style="display:none;" aria-label="Connection"></select>
                    <input class="form-control" type="text" id="connection" name="connection" placeholder="Lab VM"
                           value="<?= e((string) ($content['connection'] ?? '')) ?>">
                    <p class="muted" id="connection_hint" style="font-size:0.85rem; margin:6px 0 0;">
                        Connections are the same for every learner. The learner's own Guacamole login opens the selected connection.
                    </p>
                </div>
            </div>
            <div class="form-group"><label for="instructions">Instructions (optional)</label>
                <textarea class="form-control" id="instructions" name="instructions" rows="6" data-richtext><?= e((string) ($content['instructions'] ?? '')) ?></textarea></div>

        <?php else: ?>
            <div class="alert alert-info">
                The editor for <?= e(LessonService::TYPES[$type] ?? $type) ?> lessons arrives in a later phase.
                You can still set the title and status.
            </div>
        <?php endif; ?>

        <?php require APP_ROOT . '/includes/partials/lesson-attachments.php'; ?>

        <?php if ($type !== 'guacamole'): ?>
            <?php
            $lab   = (array) ($content['lab'] ?? []);
            $labOn = !empty($lab['enabled']);
            $labType = (string) ($lab['type'] ?? 'container');
            if (!in_array($labType, ['container', 'ansible', 'vm'], true)) { $labType = 'container'; }
            ?>
            <details class="card" style="margin:14px 0; padding:12px;" <?= $labOn ? 'open' : '' ?>>
                <summary style="cursor:pointer; font-weight:600;"><i class="bi bi-pc-display"></i> Live Lab (Try It Now)</summary>
                <p class="muted" style="font-size:0.85rem; margin-top:8px;">
                    Give learners a disposable machine they can open right in the browser.  The launch button
                    appears only where you place it: use the "Try-It Lab" toolbar button, or type the shortcode
                    <code>[[trylab]]</code>, in the body of a Text lesson or the notes of a Video lesson.  Saving
                    this panel alone shows nothing to the learner.  The lab is optional practice: the lesson can be
                    marked complete without launching it.
                </p>
                <div class="form-group">
                    <label for="lab_type">Lab backend</label>
                    <select class="form-control" id="lab_type" name="lab_type" data-lab-type>
                        <option value="" <?= !$labOn ? 'selected' : '' ?>>Select Lab (no live lab)</option>
                        <option value="container" <?= $labOn && $labType === 'container' ? 'selected' : '' ?>>Container: single disposable machine</option>
                        <option value="ansible" <?= $labOn && $labType === 'ansible' ? 'selected' : '' ?>>Container group: multi-node Ansible (control + managed; needs Sysbox on the lab node)</option>
                        <option value="vm" <?= $labOn && $labType === 'vm' ? 'selected' : '' ?>>Proxmox: full pooled VM (Rocky, Windows, ...)</option>
                        <option value="guacamole" <?= $labOn && $labType === 'guacamole' ? 'selected' : '' ?>>Guacamole: connect to an external machine</option>
                    </select>
                    <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                        Choose a backend to add a live lab; only its settings show below.  <strong>Select Lab</strong> means no lab.
                    </p>
                </div>

                <!-- Single-container-only fields -->
                <div data-lab-when="container">
                    <div class="card-grid">
                        <div class="form-group">
                            <label for="lab_image">Machine image</label>
                            <select class="form-control" id="lab_image" name="lab_image">
                                <?php foreach (GuacamoleService::labImages() as $img => $label): ?>
                                    <option value="<?= e($img) ?>" <?= ($lab['image'] ?? '') === $img ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="muted" style="font-size:0.82rem;">
                                The lab node installer builds only <code>kali-lab-ssh</code> and <code>kali-lab-gui</code>.
                                Any other image must be built or pulled on every lab node first, or the launch fails.
                            </span>
                        </div>
                        <div class="form-group">
                            <label for="lab_protocol">Access</label>
                            <select class="form-control" id="lab_protocol" name="lab_protocol">
                                <?php foreach (['ssh' => 'Terminal (SSH)', 'rdp' => 'Desktop (RDP)', 'vnc' => 'Desktop (VNC)'] as $p => $pl): ?>
                                    <option value="<?= e($p) ?>" <?= ($lab['protocol'] ?? 'ssh') === $p ? 'selected' : '' ?>><?= e($pl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="lab_companion">Sidecar container (optional)</label>
                        <?php $curCompanion = (string) ($lab['companion_image'] ?? ''); ?>
                        <select class="form-control" id="lab_companion" name="lab_companion">
                            <?php foreach (GuacamoleService::labCompanions() as $ci => $cl): ?>
                                <option value="<?= e($ci) ?>" <?= $curCompanion === $ci ? 'selected' : '' ?>><?= e($cl) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                            A second machine launched beside this one on a private per-lab network so the two can
                            talk.  Used by the web-app challenge: the primary Kali box reaches the DAST scanner at
                            <code>http://dast:8888</code>, and the scanner reaches this lab's app at
                            <code>http://target:5000</code>.  Leave as <strong>None</strong> for an ordinary single-machine lab.
                        </p>
                    </div>
                </div>

                <!-- Ansible-group-only fields -->
                <div data-lab-when="ansible">
                    <div class="form-group">
                        <label for="lab_nodes">Managed nodes</label>
                        <input class="form-control" type="number" id="lab_nodes" name="lab_nodes" min="1" max="4"
                               value="<?= e((string) ($lab['nodes'] ?? 2)) ?>">
                        <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                            Number of managed nodes provisioned alongside the control node (1&ndash;4).  The
                            learner opens a terminal on the control node.  A group lab needs the Sysbox runtime and
                            the <code>rocky-ansible-control</code> and <code>rocky-ansible-node</code> images on every
                            lab node.  The lab node installer sets up neither, and the launch fails without them.
                        </p>
                    </div>
                </div>

                <!-- VM-pool-only fields -->
                <div data-lab-when="vm">
                    <div class="card-grid">
                        <div class="form-group">
                            <label for="lab_pool">VM pool</label>
                            <select class="form-control" id="lab_pool" name="lab_pool">
                                <?php
                                $vmPools = \Lms\PveNodeService::poolLabels();
                                foreach (\Lms\PveNodeService::labelsInUse() as $lbl) {
                                    if (!isset($vmPools[$lbl])) { $vmPools[$lbl] = $lbl; }
                                }
                                $curPool = (string) ($lab['pool'] ?? 'rocky-rhcsa');
                                foreach ($vmPools as $k => $v): ?>
                                    <option value="<?= e($k) ?>" <?= $curPool === $k ? 'selected' : '' ?>><?= e($v) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="card-grid">
                        <div class="form-group">
                            <label for="lab_login_user">Console login (hint)</label>
                            <input class="form-control" id="lab_login_user" name="lab_login_user"
                                   placeholder="student" value="<?= e((string) ($lab['login_user'] ?? '')) ?>">
                        </div>
                        <div class="form-group">
                            <label for="lab_login_note">Password / note (hint)</label>
                            <input class="form-control" id="lab_login_note" name="lab_login_note"
                                   placeholder="Leave blank for the site setting" value="<?= e((string) ($lab['login_note'] ?? '')) ?>">
                        </div>
                    </div>
                    <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                        The pool is which kind of VM to hand out.  Login hint defaults to <code>student</code> /
                        the password entered under Live Labs (Rocky); for a Windows pool set e.g. <code>Administrator</code> and the
                        password you baked into the template.
                    </p>
                </div>

                <!-- Guacamole-only fields -->
                <div data-lab-when="guacamole">
                    <div class="form-group">
                        <label for="guac_base_url">Guacamole server URL</label>
                        <input class="form-control" type="url" id="guac_base_url" name="base_url"
                               placeholder="https://guac.example.com" value="<?= e((string) ($content['base_url'] ?? '')) ?>">
                    </div>
                    <div class="card-grid">
                        <div class="form-group">
                            <label for="lab_guac_username">Username</label>
                            <input class="form-control" type="text" id="lab_guac_username" name="guac_username"
                                   autocomplete="off" value="<?= e((string) ($content['guac_username'] ?? '')) ?>">
                        </div>
                        <div class="form-group">
                            <label for="lab_guac_password">Password</label>
                            <input class="form-control" type="password" id="lab_guac_password" name="guac_password"
                                   autocomplete="new-password" placeholder="<?= !empty($content['guac_password']) ? 'Stored, leave blank to keep' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label for="lab_guac_totp">TOTP secret (if 2FA)</label>
                            <input class="form-control" type="password" id="lab_guac_totp" name="guac_totp_secret"
                                   autocomplete="off" placeholder="<?= !empty($content['guac_totp_secret']) ? 'Stored, leave blank to keep' : '' ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="lab_connection">Connection name</label>
                        <input class="form-control" type="text" id="lab_connection" name="connection"
                               placeholder="Lab VM" value="<?= e((string) ($content['connection'] ?? '')) ?>">
                        <span class="muted" style="font-size:0.82rem;">The named Guacamole connection opened for the learner; the LMS signs in with the account above.</span>
                    </div>
                </div>

                <!-- Internet access: applies to a single container and to every node of a group -->
                <div class="form-group" data-lab-when="container ansible">
                    <label for="lab_net">Internet access</label>
                    <?php
                    $labNet = (string) ($lab['net_mode'] ?? (!empty($lab['allow_internet']) ? 'full' : 'none'));
                    if ($labNet === 'apt') { $labNet = 'kali-mirrors'; } // legacy alias
                    ?>
                    <select class="form-control" id="lab_net" name="lab_net">
                        <?php foreach (LabNetRuleService::modeOptions() as $val => $label): ?>
                            <option value="<?= e($val) ?>" <?= $labNet === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                        "None" fully isolates the lab (no internet).  An "Allow only" rule lets learners
                        reach just those sites without opening the box to the wider internet.  Manage rules
                        in <a href="/admin/labs.php#net-rules">Live Labs &rarr; Internet access rules</a>.
                    </p>
                </div>

                <div class="form-group" data-lab-when="container">
                    <label style="display:flex; gap:8px; align-items:center;">
                        <input type="checkbox" name="lab_private_nets" value="1"<?= !empty($lab['private_nets']) ? ' checked' : '' ?>>
                        Also allow the approved private networks
                    </label>
                    <p class="muted" style="font-size:0.82rem; margin-top:5px;">
                        Lets this lab reach the private networks an administrator has approved in
                        <a href="/admin/labs.php#private-nets">Live Labs &rarr; Private networks</a>, for example a
                        practice target network, without giving it the internet.  Works with "None" and with an
                        "Allow only" rule.  A "Full" internet lab reaches the approved networks already.
                    </p>
                </div>

                <div class="form-group" data-lab-when="container ansible vm">
                    <label for="lab_ttl">Time limit (minutes)</label>
                    <input class="form-control" type="number" id="lab_ttl" name="lab_ttl" min="1" max="240"
                           value="<?= e((string) ($lab['ttl_minutes'] ?? 30)) ?>">
                    <span class="muted" style="font-size:0.82rem;">
                        How many minutes a VM (or container) lab stays up before the machine is reclaimed.  A
                        container lab ends when this limit runs out or when the same learner starts another lab.
                        Closing the browser tab does not end it, and learners have no End button.
                    </span>
                </div>
                <div class="form-group" data-lab-when="container ansible">
                    <label for="lab_idle">Idle timeout (minutes)</label>
                    <input class="form-control" type="number" id="lab_idle" name="lab_idle" min="1" max="120"
                           value="<?= e((string) ($lab['idle_minutes'] ?? 10)) ?>">
                    <span class="muted" style="font-size:0.82rem;">
                        Saved, but not enforced in this version: an idle lab is not ended early.  Only the time
                        limit ends a lab.
                    </span>
                </div>
            </details>
            <script nonce="<?= e(cspNonce()) ?>">
            (function () {
                var sel = document.querySelector('[data-lab-type]');
                if (!sel) { return; }
                var blocks = document.querySelectorAll('[data-lab-when]');
                function sync() {
                    blocks.forEach(function (b) {
                        var when = b.getAttribute('data-lab-when').split(/\s+/);
                        b.style.display = when.indexOf(sel.value) !== -1 ? '' : 'none';
                    });
                }
                sel.addEventListener('change', sync);
                sync();
            })();
            </script>
        <?php endif; ?>

        <div id="lesson-upload-progress" hidden style="margin:12px 0;">
            <div style="height:16px; background:#eee; border-radius:8px; overflow:hidden;">
                <div id="lesson-upload-bar" style="height:100%; width:0%; background:var(--brand,#d71105); transition:width .12s ease;"></div>
            </div>
            <div id="lesson-upload-pct" class="muted" style="font-size:0.85rem; margin-top:5px;">0%</div>
            <div id="lesson-upload-note" class="muted" style="font-size:0.85rem; margin-top:3px;"></div>
        </div>
        <div id="lesson-upload-msg"></div>
        <button class="btn" type="submit" id="lesson-save-btn"><i class="bi bi-save"></i> Save lesson</button>
        <button class="btn btn-secondary" type="button" id="lesson-upload-cancel" hidden>Cancel upload</button>
    </form>
    <script src="<?= e(asset('/assets/js/chunked-upload.js')) ?>"></script>
    <script src="<?= e(asset('/assets/js/lesson-upload.js')) ?>"></script>
    <?php if (in_array($type, ['quiz', 'exam', 'survey', 'assignment'], true)): ?>
        <p style="margin-top:14px;">
            <a class="btn btn-secondary" href="/lessons/assessment-edit.php?c=<?= e($lessonToken) ?>">
                <i class="bi bi-list-check"></i> Manage questions
            </a>
        </p>
    <?php endif; ?>
</div>

<script src="<?= e(asset('/assets/js/rich-text.js')) ?>"></script>
<?php if ($type === 'guacamole'): ?><script src="<?= e(asset('/assets/js/guac-connections.js')) ?>"></script><?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
