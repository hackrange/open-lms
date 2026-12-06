<?php
/**
 * Email integration: SMTP and Microsoft Graph settings, sending, and a test
 * email. Settings live in app_config and fall back to config.php mail.*.
 *
 * Author: Tim Rice
 *
 * When email is disabled, messages are logged instead of sent.
 */

declare(strict_types=1);

namespace Lms;

use PHPMailer\PHPMailer\PHPMailer;

final class MailService
{
    public const ENCRYPTION_MODES = ['none' => 'None', 'tls' => 'STARTTLS', 'ssl' => 'SSL/TLS'];
    public const METHODS = ['smtp' => 'SMTP', 'microsoft_graph' => 'Microsoft 365 (Graph API)'];

    /** @var array{token: string, expiry: int}|null in-request Graph token cache */
    private static ?array $graphToken = null;

    /**
     * Effective settings: database first, then config.php mail.*, then a default.
     *
     * @return array<string, string>
     */
    public static function config(): array
    {
        return [
            'enabled'      => Settings::get('email_enabled', (Config::get('mail.enabled', false) ? '1' : '0')) ?? '0',
            'method'       => Settings::get('email_method', (string) Config::get('mail.method', 'smtp')) ?? 'smtp',
            'from_name'    => Settings::get('email_from_name', (string) Config::get('mail.from_name', appName())) ?? '',
            'from_email'   => Settings::get('email_from_email', (string) Config::get('mail.from_address', 'no-reply@example.com')) ?? '',
            'host'         => Settings::get('smtp_host', (string) Config::get('mail.host', 'localhost')) ?? 'localhost',
            'port'         => Settings::get('smtp_port', (string) Config::get('mail.port', 25)) ?? '25',
            'encryption'   => Settings::get('smtp_encryption', (string) Config::get('mail.encryption', 'none')) ?? 'none',
            'username'     => Settings::get('smtp_username', (string) Config::get('mail.username', '')) ?? '',
            'password'     => Settings::get('smtp_password', (string) Config::get('mail.password', '')) ?? '',
            'ms_tenant_id' => Settings::get('email_ms_tenant_id', '') ?? '',
            'ms_client_id' => Settings::get('email_ms_client_id', '') ?? '',
            'ms_secret'    => Settings::get('email_ms_client_secret', '') ?? '',
            'ms_sender'    => Settings::get('email_ms_sender', '') ?? '',
        ];
    }

    public static function method(): string
    {
        $m = self::config()['method'];
        return isset(self::METHODS[$m]) ? $m : 'smtp';
    }

    public static function isEnabled(): bool
    {
        return self::config()['enabled'] === '1';
    }

    /**
     * Persist settings from an admin form. A blank password keeps the stored one.
     *
     * @param array<string, mixed> $input
     */
    public static function save(int $actorId, array $input): void
    {
        Settings::set('email_enabled', !empty($input['email_enabled']) ? '1' : '0');

        $method = (string) ($input['method'] ?? 'smtp');
        Settings::set('email_method', isset(self::METHODS[$method]) ? $method : 'smtp');

        Settings::set('email_from_name', trim((string) ($input['from_name'] ?? '')));
        $fromEmail = strtolower(trim((string) ($input['from_email'] ?? '')));
        if ($fromEmail === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            Settings::set('email_from_email', $fromEmail);
        }

        // SMTP settings.
        Settings::set('smtp_host', trim((string) ($input['host'] ?? 'localhost')));
        $port = (int) ($input['port'] ?? 25);
        Settings::set('smtp_port', (string) ($port > 0 && $port <= 65535 ? $port : 25));
        $enc = (string) ($input['encryption'] ?? 'none');
        Settings::set('smtp_encryption', isset(self::ENCRYPTION_MODES[$enc]) ? $enc : 'none');
        Settings::set('smtp_username', trim((string) ($input['username'] ?? '')));
        // Only overwrite the password when a new one is supplied.
        $password = (string) ($input['password'] ?? '');
        if ($password !== '') {
            Settings::set('smtp_password', $password, true);
        }

        // Microsoft 365 Graph settings.
        Settings::set('email_ms_tenant_id', trim((string) ($input['ms_tenant_id'] ?? '')));
        Settings::set('email_ms_client_id', trim((string) ($input['ms_client_id'] ?? '')));
        Settings::set('email_ms_sender', strtolower(trim((string) ($input['ms_sender'] ?? ''))));
        $secret = (string) ($input['ms_secret'] ?? '');
        if ($secret !== '') {
            Settings::set('email_ms_client_secret', $secret, true);
        }

        AuditLog::record('email_config_update', $actorId, 'email', null);
    }

    /**
     * @param array{email?:string, name?:string, reply_to?:string}|null $sender
     *        who the message is from, when it is not the configured address
     */
    private static function buildMailer(?array $sender = null): PHPMailer
    {
        $c = self::config();
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $c['host'];
        $mail->Port = (int) $c['port'];

        if ($c['encryption'] === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($c['encryption'] === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }

        if ($c['username'] !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $c['username'];
            $mail->Password = $c['password'];
        }

        $fromEmail = trim((string) ($sender['email'] ?? ''));
        $fromName  = trim((string) ($sender['name'] ?? ''));
        $mail->setFrom(
            $fromEmail !== '' ? $fromEmail : ($c['from_email'] ?: 'no-reply@example.com'),
            $fromName !== '' ? $fromName : ($c['from_name'] ?: appName())
        );
        $replyTo = trim((string) ($sender['reply_to'] ?? ''));
        if ($replyTo !== '') {
            $mail->addReplyTo($replyTo, $fromName !== '' ? $fromName : '');
        }
        $mail->CharSet = 'UTF-8';
        $mail->isHTML(true);
        return $mail;
    }

    /**
     * Deliver a fully prepared message by the configured transport.
     *
     * @throws MailException on SMTP failure
     * @throws \RuntimeException on Graph failure
     */
    private static function dispatch(PHPMailer $mail): void
    {
        if (self::method() === 'microsoft_graph') {
            self::sendViaGraph($mail);
            return;
        }
        $mail->send();
    }

    /** OAuth2 client-credentials token for Microsoft Graph, cached for the request. */
    private static function graphToken(): string
    {
        if (self::$graphToken !== null && time() < self::$graphToken['expiry']) {
            return self::$graphToken['token'];
        }
        $c = self::config();
        if ($c['ms_tenant_id'] === '' || $c['ms_client_id'] === '' || $c['ms_secret'] === '') {
            throw new \RuntimeException('Microsoft 365 Graph credentials are not configured.');
        }

        $url  = 'https://login.microsoftonline.com/' . rawurlencode($c['ms_tenant_id']) . '/oauth2/v2.0/token';
        $body = http_build_query([
            'client_id'     => $c['ms_client_id'],
            'client_secret' => $c['ms_secret'],
            'scope'         => 'https://graph.microsoft.com/.default',
            'grant_type'    => 'client_credentials',
        ]);
        [$status, $response, $err] = self::httpPost($url, $body, ['Content-Type: application/x-www-form-urlencoded']);
        if ($response === null) {
            throw new \RuntimeException('Graph token request failed: ' . $err);
        }
        $data = json_decode($response, true);
        if ($status !== 200 || empty($data['access_token'])) {
            throw new \RuntimeException('Graph token request failed: '
                . ($data['error_description'] ?? $data['error'] ?? ('HTTP ' . $status)));
        }
        self::$graphToken = [
            'token'  => (string) $data['access_token'],
            'expiry' => time() + (int) ($data['expires_in'] ?? 3600) - 60,
        ];
        return self::$graphToken['token'];
    }

    /** Send through the Graph sendMail endpoint. */
    private static function sendViaGraph(PHPMailer $mail): void
    {
        $c = self::config();
        // A message that names its author sends from that person's mailbox.
        $default = $c['ms_sender'] !== '' ? $c['ms_sender'] : $c['from_email'];
        $sender  = (trim($mail->From) !== '' && strcasecmp($mail->From, (string) $c['from_email']) !== 0)
            ? trim($mail->From)
            : $default;
        if ($sender === '') {
            throw new \RuntimeException('Microsoft 365 sender address is not configured.');
        }
        $token = self::graphToken();

        $to = [];
        foreach ($mail->getToAddresses() as $addr) {
            $entry = ['emailAddress' => ['address' => $addr[0]]];
            if (!empty($addr[1])) {
                $entry['emailAddress']['name'] = $addr[1];
            }
            $to[] = $entry;
        }

        // Inline base64. Graph caps sendMail at about 3 MB, so a larger
        // attachment fails the send.
        $files = [];
        foreach ($mail->getAttachments() as $a) {
            $path = (string) ($a[0] ?? '');
            if ($path === '' || !is_file($path)) {
                continue;
            }
            $bytes = @file_get_contents($path);
            if ($bytes === false) {
                continue;
            }
            $files[] = [
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => (string) ($a[2] ?? basename($path)),
                'contentType'  => (string) ($a[4] ?? 'application/octet-stream'),
                'contentBytes' => base64_encode($bytes),
            ];
        }

        $message = [
            'subject'      => $mail->Subject,
            'body'         => ['contentType' => 'HTML', 'content' => $mail->Body],
            'toRecipients' => $to,
            'from'         => ['emailAddress' => ['address' => $sender]],
        ];
        $replyTo = [];
        foreach ($mail->getReplyToAddresses() as $addr) {
            $entry = ['emailAddress' => ['address' => $addr[0]]];
            if (!empty($addr[1])) {
                $entry['emailAddress']['name'] = $addr[1];
            }
            $replyTo[] = $entry;
        }
        if ($replyTo !== []) {
            $message['replyTo'] = $replyTo;
        }
        if ($files !== []) {
            $message['attachments'] = $files;
        }
        $payload = json_encode(['message' => $message, 'saveToSentItems' => false]);

        $url = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($sender) . '/sendMail';
        [$status, $response, $err] = self::httpPost($url, $payload, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);
        if ($response === null) {
            throw new \RuntimeException('Graph sendMail request failed: ' . $err);
        }
        if ($status !== 202) {
            $data = json_decode($response, true);
            throw new \RuntimeException('Graph sendMail failed: '
                . ($data['error']['message'] ?? ('HTTP ' . $status)));
        }
    }

    /**
     * @param string[] $headers
     * @return array{0:int,1:?string,2:string} [httpStatus, body|null, error]
     */
    private static function httpPost(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        return [$status, $response === false ? null : (string) $response, $error];
    }

    /** Send an HTML message. When email is disabled, log it and report success. */
    public static function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        array $attachments = [],
        ?array $sender = null
    ): bool {
        if (!self::isEnabled()) {
            // The body can carry reset links and one-time codes, so it is not logged.
            error_log('[mail disabled] To: ' . $toEmail . ' Subject: ' . $subject);
            return true;
        }

        $build = static function (?array $from) use ($toEmail, $toName, $subject, $htmlBody, $attachments): PHPMailer {
            $mail = self::buildMailer($from);
            $mail->addAddress($toEmail, $toName);
            $mail->Subject = $subject;
            $mail->Body    = $htmlBody;
            $mail->AltBody = strip_tags($htmlBody);
            foreach ($attachments as $a) {
                $path = (string) ($a['path'] ?? '');
                if ($path !== '' && is_file($path)) {
                    $mail->addAttachment($path, (string) ($a['name'] ?? basename($path)));
                }
            }
            return $mail;
        };

        try {
            $mail = $build($sender);
            self::dispatch($mail);
            return true;
        } catch (\Throwable $e) {
            $why = (($mail ?? null) && $mail->ErrorInfo) ? $mail->ErrorInfo : $e->getMessage();
            // If the provider refuses send-as, resend from the platform address
            // with the author on Reply-To.
            if ($sender !== null && ($sender['email'] ?? '') !== '') {
                error_log('Mail send as ' . $sender['email'] . ' refused (' . $why . '); retrying as the configured sender.');
                try {
                    self::dispatch($build(['email' => '', 'name' => $sender['name'] ?? '', 'reply_to' => $sender['email']]));
                    return true;
                } catch (\Throwable $e2) {
                    $why = $e2->getMessage();
                }
            }
            error_log('Mail send failed: ' . $why);
            return false;
        }
    }

    /**
     * Send a test email, even when email is disabled.
     *
     * @return array{status: string, message: string}
     */
    public static function sendTest(string $recipient): array
    {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Enter a valid recipient email address.'];
        }
        $c    = self::config();
        $when = date('F j, Y \a\t g:i A T');
        $app  = e(appName());
        if (self::method() === 'microsoft_graph') {
            $rows = [
                'Transport' => 'Microsoft 365 (Graph API)',
                'Tenant ID' => $c['ms_tenant_id'],
                'Sender'    => $c['ms_sender'] !== '' ? $c['ms_sender'] : $c['from_email'],
                'Sent at'   => $when,
            ];
        } else {
            $rows = [
                'Transport'  => 'SMTP',
                'SMTP host'  => $c['host'],
                'SMTP port'  => $c['port'],
                'Encryption' => self::ENCRYPTION_MODES[$c['encryption']] ?? $c['encryption'],
                'From'       => $c['from_name'] . ' <' . $c['from_email'] . '>',
                'Sent at'    => $when,
            ];
        }
        $tableRows = '';
        foreach ($rows as $label => $value) {
            $tableRows .= '<tr><td style="padding:8px 12px;background:#f5f5f5;border:1px solid #e0e0e0;font-weight:bold;">'
                . e($label) . '</td><td style="padding:8px 12px;border:1px solid #e0e0e0;">' . e((string) $value) . '</td></tr>';
        }
        $html = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;">'
            . '<h2>' . $app . ' test email</h2>'
            . '<p>If you are reading this, your email configuration is working correctly.</p>'
            . '<table style="width:100%;border-collapse:collapse;margin-top:12px;">' . $tableRows . '</table>'
            . '<p style="color:#777;font-size:12px;margin-top:16px;">This is a test message from the ' . $app
            . ' admin panel. No action is required.</p></div>';

        try {
            $mail = self::buildMailer();
            $mail->addAddress($recipient);
            $mail->Subject = appName() . ' - Test Email';
            $mail->Body    = $html;
            $mail->AltBody = 'Test email from ' . appName() . '. Your email configuration is working correctly.';
            self::dispatch($mail);
            AuditLog::record('email_test_sent', 0, 'email', null, 'to=' . $recipient);
            return ['status' => 'ok', 'message' => 'Test email sent to ' . $recipient . '.'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => 'Failed to send: ' . (($mail ?? null) && $mail->ErrorInfo ? $mail->ErrorInfo : $e->getMessage())];
        }
    }
}
