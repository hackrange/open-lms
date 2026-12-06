<?php
/**
 * Per-student lab identity: a cluster, Git account and registry token created
 * on the lab services host at first use, cached here, and passed to the lab
 * container as environment.
 *
 * A lesson opts in with content['lab']['identity'] = true.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class LabIdentityService
{
    /** Bump when the identity gains a field; cached copies are then re-fetched once. */
    private const IDENTITY_VERSION = 2;

    private const URL_SETTING    = 'labs.identity_url';
    private const SECRET_SETTING = 'labs.identity_secret';
    private const TIMEOUT        = 180;   // creating a cluster takes a while

    public static function configured(): bool
    {
        return self::endpoint() !== '' && self::secret() !== '';
    }

    private static function endpoint(): string
    {
        return rtrim((string) Settings::get(self::URL_SETTING, ''), '/');
    }

    private static function secret(): string
    {
        return (string) Settings::get(self::SECRET_SETTING, '');
    }

    /** The learner's name on the lab services host; built from the user id only. */
    public static function slug(int $userId): string
    {
        return 'student' . $userId;
    }

    /** The learner's identity, created on first use; null if the service is unavailable. */
    public static function ensure(int $userId): ?array
    {
        if ($userId <= 0 || !self::configured()) {
            return null;
        }
        $cached = self::cachedCurrent($userId);
        if ($cached !== null) {
            return $cached;
        }

        $data = self::call('POST', self::slug($userId));
        if ($data === null || empty($data['git_user'])) {
            return null;
        }
        // Stamp it even if a field is missing, or every launch would POST again.
        $data['_v'] = self::IDENTITY_VERSION;
        Database::run(
            'INSERT INTO lab_identities (user_id, slug, payload, created_at)
                  VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = NOW()',
            [$userId, self::slug($userId), json_encode($data, JSON_UNESCAPED_SLASHES)]
        );
        AuditLog::record('lab_identity.create', $userId, 'lab_identity', $userId, 'created ' . self::slug($userId));
        return $data;
    }

    /**
     * True when the next ensure() must call the identity service, which can
     * take minutes.
     */
    public static function needsFetch(int $userId): bool
    {
        return $userId > 0 && self::configured() && self::cachedCurrent($userId) === null;
    }

    /** The cached identity, or null when there is none or it is out of date. */
    private static function cachedCurrent(int $userId): ?array
    {
        $cached = Database::run(
            'SELECT payload FROM lab_identities WHERE user_id = ? LIMIT 1',
            [$userId]
        )->fetchColumn();
        if ($cached === false) {
            return null;
        }
        $data = json_decode((string) $cached, true);
        // An older version is treated as missing, so new fields reach
        // learners who already have a cached identity.
        $version = (int) ($data['_v'] ?? 1);
        return is_array($data) && !empty($data['git_user']) && $version >= self::IDENTITY_VERSION
            ? $data : null;
    }

    /** Remove a learner's lab resources; safe to call when nothing exists. */
    public static function remove(int $userId): bool
    {
        if ($userId <= 0 || !self::configured()) {
            return false;
        }
        $ok = self::call('DELETE', self::slug($userId)) !== null;
        Database::run('DELETE FROM lab_identities WHERE user_id = ?', [$userId]);
        AuditLog::record('lab_identity.remove', $userId, 'lab_identity', $userId, 'removed ' . self::slug($userId));
        return $ok;
    }

    /** Environment for the lab container. The broker accepts LAB_ keys only. */
    public static function env(int $userId): array
    {
        $id = self::ensure($userId);
        if ($id === null) {
            return [];
        }
        $env = [
            'LAB_SERVICES_IP'      => (string) ($id['services_ip'] ?? ''),
            'LAB_REGISTRY_URL'     => (string) ($id['registry_url'] ?? ''),
            'LAB_REGISTRY_TOKEN'   => (string) ($id['registry_token'] ?? ''),
            // Second token, scoped to the shared course application.
            'LAB_REGISTRY_TOKEN_APP' => (string) ($id['registry_token_app'] ?? ''),
            'LAB_REGISTRY_APP'     => (string) ($id['registry_app'] ?? ''),
            // Registry portal login; npm and pip use the token instead.
            'LAB_REGISTRY_USER'    => (string) ($id['registry_user'] ?? $id['git_user'] ?? ''),
            'LAB_REGISTRY_PASSWORD' => (string) ($id['registry_password'] ?? ''),
            'LAB_GIT_URL'          => (string) ($id['git_url'] ?? ''),
            'LAB_GIT_USER'         => (string) ($id['git_user'] ?? ''),
            'LAB_GIT_PASSWORD'     => (string) ($id['git_password'] ?? ''),
            'LAB_K8S_API'          => (string) ($id['k8s_api'] ?? ''),
            // Findings platform account.
            'LAB_SAST_URL'         => (string) ($id['sast_url'] ?? ''),
            // TOTP secret enrolled by the provisioner; the lab shows a working code.
            'LAB_SAST_TOTP'        => (string) ($id['sast_totp_secret'] ?? ''),
            'LAB_SAST_USER'        => (string) ($id['sast_user'] ?? ''),
            'LAB_SAST_PASSWORD'    => (string) ($id['sast_password'] ?? ''),
            'LAB_KUBECONFIG_B64'   => $id['kubeconfig'] ?? '' ? base64_encode((string) $id['kubeconfig']) : '',
        ];
        return array_filter($env, static fn ($v) => $v !== '');
    }

    private static function call(string $method, string $slug): ?array
    {
        $ch = curl_init(self::endpoint() . '/student/' . rawurlencode($slug));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => ['X-Lab-Secret: ' . self::secret(), 'Accept: application/json'],
        ]);
        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status >= 300) {
            error_log('lab identity: ' . ($err !== '' ? $err : 'HTTP ' . $status . ' ' . substr((string) $body, 0, 200)));
            return null;
        }
        $data = json_decode((string) $body, true);
        return is_array($data) ? $data : null;
    }
}
