<?php
/**
 * A learner's own mail preferences: for now, their signature and where it goes.
 *
 * Author: Tim Rice
 *
 * The signature is sanitized on save, so the stored HTML is safe to use as is.
 */

declare(strict_types=1);

namespace Lms;

final class MailPrefsService
{
    private const MAX_LENGTH = 20000;

    /**
     * This user's preferences, with defaults for someone who has never saved.
     *
     * @return array{signature: string, sign_new: bool, sign_reply: bool}
     */
    public static function get(int $userId): array
    {
        $row = Database::run('SELECT * FROM user_mail_prefs WHERE user_id = ?', [$userId])->fetch();
        return [
            'signature'  => (string) ($row['signature_html'] ?? ''),
            'sign_new'   => $row ? (int) $row['sign_new'] === 1 : true,
            'sign_reply' => $row ? (int) $row['sign_reply'] === 1 : true,
        ];
    }

    /** Save the signature and where it should be used. */
    public static function save(int $userId, string $signatureHtml, bool $signNew, bool $signReply): void
    {
        $clean = HtmlSanitizer::clean(mb_substr($signatureHtml, 0, self::MAX_LENGTH));
        if (trim(strip_tags($clean, '<img><br>')) === '' && stripos($clean, '<img') === false) {
            $clean = '';   // nothing but markup: treat as cleared
        }
        Database::run(
            'INSERT INTO user_mail_prefs (user_id, signature_html, sign_new, sign_reply)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE signature_html = VALUES(signature_html),
                 sign_new = VALUES(sign_new), sign_reply = VALUES(sign_reply)',
            [$userId, $clean, $signNew ? 1 : 0, $signReply ? 1 : 0]
        );
    }

    /** The signature block for a message, or '' when there is nothing to add. */
    public static function blockFor(int $userId, string $mode): string
    {
        $p = self::get($userId);
        if ($p['signature'] === '') {
            return '';
        }
        $wanted = $mode === 'new' ? $p['sign_new'] : $p['sign_reply'];
        if (!$wanted) {
            return '';
        }
        // Inline styling only: mail clients drop stylesheets.
        return '<br><div style="color:#444;">' . $p['signature'] . '</div>';
    }
}
