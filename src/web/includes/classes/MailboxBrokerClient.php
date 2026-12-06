<?php
/**
 * Client for the mailbox broker on the school mail server (mailbox-broker.py).
 * Authenticates with an X-Broker-Token header; URL and token are instance settings.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class MailboxBrokerClient
{
    /** The broker refuses larger batches. */
    public const BATCH = 100;

    public static function isConfigured(): bool
    {
        return self::url() !== '' && self::token() !== '';
    }

    /** ['ok'=>bool,'domain'=>..,'mailboxes'=>int] or null when unreachable. */
    public static function health(): ?array
    {
        return self::call('/health', [], 15, 'GET');
    }

    /**
     * Which of these addresses already exist on the mail server.
     *
     * @param string[] $addresses
     * @return array<string, array{exists: ?bool, linkable: bool}>|null
     */
    public static function lookup(array $addresses): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($addresses)), 500) as $chunk) {
            $r = self::call('/lookup', ['addresses' => $chunk]);
            if (!is_array($r) || !is_array($r['addresses'] ?? null)) {
                return null;
            }
            $out += $r['addresses'];
        }
        return $out;
    }

    /**
     * Push desired mailbox states, at most BATCH per call.
     *
     * @param array<int, array{address:string, name:string, password:?string, active:bool, mode:string}> $items
     * @return array<int, array>|null one result per item, in order
     */
    public static function sync(array $items): ?array
    {
        if (count($items) > self::BATCH) {
            throw new \InvalidArgumentException('Too many mailboxes in one batch.');
        }
        $r = self::call('/sync', ['mailboxes' => array_values($items)]);
        return is_array($r) && is_array($r['results'] ?? null) ? $r['results'] : null;
    }

    /**
     * Unseen INBOX messages per address; null for one the server cannot open.
     *
     * @param string[] $addresses
     * @return array<string, ?int>|null null when the broker did not answer
     */
    public static function unread(array $addresses): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($addresses)), 500) as $chunk) {
            $r = self::call('/unread', ['addresses' => $chunk], 30);
            if (!is_array($r) || !is_array($r['unread'] ?? null)) {
                return null;
            }
            $out += $r['unread'];
        }
        return $out;
    }

    private static function url(): string
    {
        return rtrim(trim((string) Settings::get('mailbox_broker_url', '')), '/');
    }

    private static function token(): string
    {
        return (string) Settings::get('mailbox_broker_token', '');
    }

    private static function call(string $path, array $body, int $timeout = 60, string $method = 'POST'): ?array
    {
        $url   = self::url();
        $token = self::token();
        if ($url === '' || $token === '' || !str_starts_with($url, 'https://')) {
            return null;
        }
        $http = [
            'follow_location' => 0,
            'method'        => $method,
            'timeout'       => $timeout,
            'ignore_errors' => true,
            'header'        => "Content-Type: application/json\r\n" . 'X-Broker-Token: ' . $token . "\r\n",
        ];
        if ($method !== 'GET') {
            $http['content'] = json_encode($body);
        }
        $ctx  = stream_context_create(['http' => $http, 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $resp = @file_get_contents($url . $path, false, $ctx);
        if ($resp === false) {
            self::logFailure($path, error_get_last()['message'] ?? 'unknown error');
            return null;
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        $data = json_decode($resp, true);
        if ($status !== 200 || !is_array($data)) {
            self::logFailure($path, 'HTTP ' . $status . ' ' . substr(preg_replace('/\s+/', ' ', $resp), 0, 120));
            return null;
        }
        return $data;
    }

    /** Logged, not surfaced: the message can carry the broker URL. */
    private static function logFailure(string $path, string $why): void
    {
        error_log('MailboxBrokerClient: ' . $path . ' failed: ' . preg_replace('/\s+/', ' ', trim($why)));
    }
}
