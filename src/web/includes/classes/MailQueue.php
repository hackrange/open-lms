<?php
/**
 * Durable outbound email queue. The app enqueues messages (fast, no SMTP in the
 * request path) and the cron worker delivers them with retries.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class MailQueue
{
    /**
     * Queue a message. With $dedupeKey the insert is idempotent.
     *
     * @param array<int, array<string, mixed>> $attachments
     * @param array{email?:string, name?:string, reply_to?:string}|null $sender
     *        the author a message should come from, when it is not the
     *        configured service address. Null for everything automatic.
     */
    public static function enqueue(
        string $toEmail,
        string $toName,
        string $subject,
        string $bodyHtml,
        ?string $dedupeKey = null,
        array $attachments = [],
        ?array $sender = null
    ): void {
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $fromEmail = trim((string) ($sender['email'] ?? ''));
        $replyTo   = trim((string) ($sender['reply_to'] ?? ''));
        $verb = $dedupeKey !== null ? 'INSERT IGNORE' : 'INSERT';
        Database::run(
            $verb . ' INTO email_queue
                (to_email, to_name, subject, body_html, dedupe_key, attachments,
                 from_email, from_name, reply_to)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $toEmail, $toName, $subject, $bodyHtml, $dedupeKey,
                $attachments === [] ? null : json_encode($attachments, JSON_UNESCAPED_SLASHES),
                $fromEmail !== '' ? $fromEmail : null,
                trim((string) ($sender['name'] ?? '')) ?: null,
                $replyTo !== '' ? $replyTo : null,
            ]
        );
    }

    /** Seconds to wait before each retry; total attempts = entries + 1. */
    private const RETRY_BACKOFF = [60, 300, 900];

    /**
     * Deliver up to $limit due messages, retrying failures on RETRY_BACKOFF.
     *
     * @return array{sent: int, retrying: int, failed: int}
     */
    public static function process(int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));
        $rows = Database::run(
            "SELECT * FROM email_queue
             WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())
             ORDER BY id LIMIT " . $limit
        )->fetchAll();

        $sent = 0;
        $retrying = 0;
        $failed = 0;
        foreach ($rows as $m) {
            // Attachments pruned since queueing are left off.
            $attachments = MailAttachmentService::readable(
                (array) json_decode((string) ($m['attachments'] ?? ''), true)
            );
            // Rows that name an author send as them.
            $sender = ($m['from_email'] ?? null) !== null || ($m['reply_to'] ?? null) !== null
                ? [
                    'email'    => (string) ($m['from_email'] ?? ''),
                    'name'     => (string) ($m['from_name'] ?? ''),
                    'reply_to' => (string) ($m['reply_to'] ?? ''),
                ]
                : null;
            $ok = MailService::send(
                (string) $m['to_email'],
                (string) $m['to_name'],
                (string) $m['subject'],
                (string) $m['body_html'],
                $attachments,
                $sender
            );
            if ($ok) {
                Database::run(
                    "UPDATE email_queue
                     SET status = 'sent', attempts = attempts + 1, sent_at = NOW(),
                         last_error = NULL, next_attempt_at = NULL
                     WHERE id = ?",
                    [(int) $m['id']]
                );
                $sent++;
                continue;
            }
            // Schedule the next attempt, or give up.
            $attempts = (int) $m['attempts'] + 1;
            $delay    = self::RETRY_BACKOFF[$attempts - 1] ?? null;

            if ($delay !== null) {
                Database::run(
                    "UPDATE email_queue
                     SET attempts = ?, last_error = ?, next_attempt_at = (NOW() + INTERVAL ? SECOND)
                     WHERE id = ?",
                    [$attempts, 'Attempt ' . $attempts . ' failed; retrying', $delay, (int) $m['id']]
                );
                error_log(sprintf(
                    'MailQueue: attempt %d for message #%d to %s failed; retrying in %d seconds.',
                    $attempts,
                    (int) $m['id'],
                    (string) $m['to_email'],
                    $delay
                ));
                $retrying++;
                continue;
            }

            error_log(sprintf(
                'MailQueue: giving up on message #%d to %s (subject: %s) after %d attempts.',
                (int) $m['id'],
                (string) $m['to_email'],
                (string) $m['subject'],
                $attempts
            ));
            Database::run(
                "UPDATE email_queue SET status = 'failed', attempts = ?, last_error = ? WHERE id = ?",
                [$attempts, 'Delivery failed after ' . $attempts . ' attempts', (int) $m['id']]
            );
            $failed++;
        }
        return ['sent' => $sent, 'retrying' => $retrying, 'failed' => $failed];
    }

    /** Drop delivered messages older than $days to keep the table small. */
    public static function prune(int $days = 30): void
    {
        Database::run(
            "DELETE FROM email_queue WHERE status = 'sent' AND sent_at < (NOW() - INTERVAL ? DAY)",
            [max(1, $days)]
        );
    }

    /** Count pending messages (for the admin status view). */
    public static function pendingCount(): int
    {
        return (int) Database::run(
            "SELECT COUNT(*) FROM email_queue WHERE status = 'pending'"
        )->fetchColumn();
    }
}
