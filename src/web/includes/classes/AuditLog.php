<?php
/**
 * Append-only audit trail.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AuditLog
{
    public static function record(
        string $action,
        ?int $userId = null,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $detail = null
    ): void {
        // While viewing as another user, record who was really at the keyboard.
        if (isset($_SESSION['impersonator_id']) && !str_starts_with($action, 'impersonation_')) {
            $detail = trim('[acting user ' . (int) $_SESSION['impersonator_id'] . '] ' . (string) $detail);
        }
        try {
            Database::run(
                'INSERT INTO audit_log (user_id, action, entity_type, entity_id, ip_address, detail)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$userId, $action, $entityType, $entityId, Security::clientIp(), $detail]
            );
        } catch (\Throwable $e) {
            // Auditing must never break the request flow.
            error_log('Audit write failed: ' . $e->getMessage());
        }
    }
}
