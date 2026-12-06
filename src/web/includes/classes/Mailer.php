<?php
/**
 * Outbound email. Thin wrapper that delegates to MailService.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Mailer
{
    public static function send(string $toEmail, string $toName, string $subject, string $htmlBody): bool
    {
        return MailService::send($toEmail, $toName, $subject, $htmlBody);
    }
}
