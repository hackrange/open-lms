-- =============================================================================
-- LMS Platform - migration 1.0.91: RESTful certificate validation API
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. API keys for
-- outside services (CPE bodies and the like) to validate certificates through
-- /api/v1/certificates. Keys are stored only as SHA-256 hashes.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS api_tokens (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash    CHAR(64) NOT NULL,
    label         VARCHAR(120) NOT NULL,
    is_revoked    TINYINT(1) NOT NULL DEFAULT 0,
    created_by    BIGINT UNSIGNED NULL,
    last_used_at  DATETIME NULL,
    last_used_ip  VARCHAR(45) NULL,
    request_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('api_rate_per_minute', '60', 0);

-- The admin page is new; the positive WAF model refuses unknown parameters.
-- /api/v1/... already falls under the /api/ prefix row (no parameter check).
INSERT INTO waf_allowlist (path, match_type, methods, params, check_params, source)
VALUES ('/admin/api.php', 'exact', 'GET,POST',
        'action,csrf_token,download,label,token_id,rate_per_minute,certificate,email,first_name,last_name',
        1, 'manual')
ON DUPLICATE KEY UPDATE params = VALUES(params), methods = VALUES(methods);
