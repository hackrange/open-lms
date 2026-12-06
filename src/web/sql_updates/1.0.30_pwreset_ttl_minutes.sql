-- =============================================================================
-- LMS Platform - migration 1.0.30: password-reset link expiry in minutes
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Replaces the
-- hours-based reset expiry with a minutes-based one (default 60 = 1 hour).
-- The old pwreset_ttl_hours key is left in place but no longer read.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('pwreset_ttl_minutes', '60', 0);
