-- =============================================================================
-- LMS Platform - migration 1.0.28: configurable password-reset link lifetime
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Seeds the default
-- reset-link expiry (hours). Configurable in Administration -> Lockdown.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('pwreset_ttl_hours', '1', 0);
