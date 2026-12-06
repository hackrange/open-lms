-- =============================================================================
-- LMS Platform - migration 1.0.10: Lockdown (ModSecurity WAF management)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds the tables that
-- drive the ModSecurity web application firewall, seeds a default ruleset that
-- protects the app without breaking its known entry points, and grants the
-- lockdown.manage permission to the admin role. Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

-- Path-scoped whitelist / exclusion rules. Each row becomes one SecRule that
-- adjusts the engine for a matching request path (for example, keep tricky
-- endpoints in detect-only so a strict rule set never blocks them).
CREATE TABLE IF NOT EXISTS waf_whitelist_rules (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rule_id     INT UNSIGNED NOT NULL,
    match_type  ENUM('beginsWith','contains','streq','rx') NOT NULL DEFAULT 'beginsWith',
    uri         VARCHAR(255) NOT NULL,
    directive   VARCHAR(255) NOT NULL DEFAULT 'ctl:ruleEngine=DetectionOnly',
    phase       TINYINT UNSIGNED NOT NULL DEFAULT 1,
    description VARCHAR(255) NULL,
    source      ENUM('default','learned','manual') NOT NULL DEFAULT 'manual',
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wwr_rule (rule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- IP allow / block list.
CREATE TABLE IF NOT EXISTS waf_ip_rules (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip         VARCHAR(64) NOT NULL,
    mode       ENUM('allow','block') NOT NULL DEFAULT 'block',
    label      VARCHAR(160) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wir_ip (ip),
    CONSTRAINT fk_wir_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Request patterns learned from the audit log during a smoke test.
CREATE TABLE IF NOT EXISTS waf_learned_patterns (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    method     VARCHAR(10) NOT NULL,
    uri        VARCHAR(512) NOT NULL,
    rule_id    VARCHAR(20) NULL,
    hits       INT UNSIGNED NOT NULL DEFAULT 1,
    sample_ip  VARCHAR(64) NULL,
    promoted   TINYINT(1) NOT NULL DEFAULT 0,
    first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_wlp (method, uri, rule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Block / detection events ingested from the audit log.
CREATE TABLE IF NOT EXISTS waf_block_events (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    client_ip  VARCHAR(64) NULL,
    method     VARCHAR(10) NULL,
    uri        VARCHAR(512) NULL,
    rule_id    VARCHAR(20) NULL,
    message    VARCHAR(512) NULL,
    severity   VARCHAR(20) NULL,
    resolved   TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_wbe_time (event_time),
    KEY idx_wbe_ip (client_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Default ruleset: keep the app's known-tricky entry points in detect-only so
-- a strict rule set never blocks legitimate traffic (SAML XML, SCIM JSON, file
-- uploads, rich-text editors, and the admin config pages that carry secrets and
-- rule text). Every signed-in feature still logs, so the whitelist generator can
-- tighten these later. rule_id values 11000-11999 are reserved for LMS defaults.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source) VALUES
    (11001, 'beginsWith', '/saml/',                      'ctl:ruleEngine=DetectionOnly', 1, 'SAML: base64 XML assertions', 'default'),
    (11002, 'beginsWith', '/scim/',                      'ctl:ruleEngine=DetectionOnly', 1, 'SCIM: JSON provisioning', 'default'),
    (11003, 'beginsWith', '/admin/media.php',            'ctl:ruleEngine=DetectionOnly', 1, 'Media library uploads', 'default'),
    (11004, 'beginsWith', '/media.php',                  'ctl:ruleEngine=DetectionOnly', 1, 'Media streaming and download', 'default'),
    (11005, 'beginsWith', '/lessons/edit.php',           'ctl:ruleEngine=DetectionOnly', 1, 'Lesson editor rich content', 'default'),
    (11006, 'beginsWith', '/lessons/assessment-edit.php','ctl:ruleEngine=DetectionOnly', 1, 'Assessment authoring', 'default'),
    (11007, 'beginsWith', '/lessons/assessment-submit.php','ctl:ruleEngine=DetectionOnly',1,'Assessment submissions and file answers', 'default'),
    (11008, 'beginsWith', '/courses/edit.php',           'ctl:ruleEngine=DetectionOnly', 1, 'Course editor rich description', 'default'),
    (11009, 'beginsWith', '/admin/branding.php',         'ctl:ruleEngine=DetectionOnly', 1, 'Branding CSS and markup', 'default'),
    (11010, 'beginsWith', '/admin/integrations.php',     'ctl:ruleEngine=DetectionOnly', 1, 'SAML/SCIM config: PEM certs and tokens', 'default'),
    (11011, 'beginsWith', '/admin/email.php',            'ctl:ruleEngine=DetectionOnly', 1, 'Email config: credentials and secrets', 'default'),
    (11012, 'beginsWith', '/admin/lockdown.php',         'ctl:ruleEngine=DetectionOnly', 1, 'Lockdown admin (never self-block)', 'default');

-- Permission: manage the Lockdown WAF. Granted to the admin role.
INSERT INTO acl_permissions (code, module, description) VALUES
    ('lockdown.manage', 'admin', 'Manage the web application firewall (Lockdown)')
ON DUPLICATE KEY UPDATE description = VALUES(description), module = VALUES(module);

INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g JOIN acl_permissions p ON p.code = 'lockdown.manage'
WHERE g.name = 'admin';
