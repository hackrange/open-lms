-- =============================================================================
-- LMS Platform - migration 1.3.0: email integration permission
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds the
-- email.manage permission and grants it to the admin role. Existing data is
-- untouched.
-- =============================================================================
SET NAMES utf8mb4;

INSERT INTO acl_permissions (code, module, description) VALUES
    ('email.manage', 'admin', 'Configure the email integration')
ON DUPLICATE KEY UPDATE description = VALUES(description), module = VALUES(module);

-- Grant email.manage to the admin role.
INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g JOIN acl_permissions p ON p.code = 'email.manage'
WHERE g.name = 'admin';
