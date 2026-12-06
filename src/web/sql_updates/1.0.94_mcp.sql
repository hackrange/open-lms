-- =============================================================================
-- LMS Platform - migration 1.0.94: MCP authoring endpoint and personal tokens
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- /api/mcp.php lets an instructor's own AI assistant draft courses through the
-- Model Context Protocol. It is off until an administrator turns it on, and a
-- person needs the mcp.use permission and a personal token to reach it.
-- =============================================================================
SET NAMES utf8mb4;

-- A personal token acts as one user, with that user's own rights and no more.
-- Only the SHA-256 of the token is stored; the token itself is shown once.
CREATE TABLE IF NOT EXISTS user_api_tokens (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       BIGINT UNSIGNED NOT NULL,
    token_hash    CHAR(64) NOT NULL,
    label         VARCHAR(120) NOT NULL,
    scopes        VARCHAR(255) NOT NULL DEFAULT '',
    allowed_ips   VARCHAR(500) NOT NULL DEFAULT '',
    expires_at    DATETIME NOT NULL,
    is_revoked    TINYINT(1) NOT NULL DEFAULT 0,
    last_used_at  DATETIME NULL,
    last_used_ip  VARCHAR(45) NULL,
    request_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_api_token_hash (token_hash),
    KEY idx_user_api_token_user (user_id),
    CONSTRAINT fk_user_api_token_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO acl_permissions (code, module, description) VALUES
    ('mcp.use', 'courses', 'Connect an AI assistant (MCP) to draft courses')
ON DUPLICATE KEY UPDATE description = VALUES(description), module = VALUES(module);

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('mcp_enabled', '0', 0),
    ('mcp_rate_per_minute', '60', 0);

-- New form fields on existing pages: the positive WAF model refuses any
-- parameter it has not been told about.
UPDATE waf_allowlist SET params = CONCAT(params, ',mcp_enabled')
 WHERE path = '/admin/api.php' AND FIND_IN_SET('mcp_enabled', params) = 0;
UPDATE waf_allowlist SET params = CONCAT(params, ',token_label,token_days,token_ips,token_scopes,token_id')
 WHERE path = '/profile.php' AND FIND_IN_SET('token_label', params) = 0;
UPDATE waf_allowlist SET params = CONCAT(params, ',token_id')
 WHERE path = '/admin/api.php' AND FIND_IN_SET('token_id', params) = 0;

-- Lesson text sent through MCP is HTML inside JSON, which the attack rules
-- would read as an attack. It is cleaned by HtmlSanitizer before it is stored,
-- exactly like the lesson editor, so the rules only log on this one path.
INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11030, 'streq', '/api/mcp.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'MCP authoring posts lesson HTML as JSON; sanitized before storage', 'default', 1);
