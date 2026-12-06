-- Positive security model (allowlist) for the WAF. Each row is a legitimate
-- request surface learned from real usage or seeded from the codebase: a path,
-- the HTTP methods it accepts, and the parameter base-names it accepts. The
-- Lockdown feature generates ModSecurity rules from these rows that deny
-- anything outside the allowlist.
CREATE TABLE IF NOT EXISTS waf_allowlist (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    path        VARCHAR(255) NOT NULL,
    match_type  ENUM('exact','prefix','regex') NOT NULL DEFAULT 'exact',
    methods     VARCHAR(64) NOT NULL DEFAULT 'GET,POST',
    params      TEXT NULL,                 -- comma-separated allowed base param names
    check_params TINYINT(1) NOT NULL DEFAULT 1,
    source      ENUM('baseline','learned','manual') NOT NULL DEFAULT 'learned',
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    hits        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_waf_allow_path (path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
