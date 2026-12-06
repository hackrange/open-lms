-- =============================================================================
-- LMS Platform - migration 1.0.27: self-service password reset defaults
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Seeds defaults for
-- the self-service password-reset flow. Reset tokens reuse the existing
-- user_tokens table (type = 'password_reset'); no schema change is needed.
--
--   pwreset_enabled    '1' = the "forgot password" flow is available
--   pwreset_ip_max     reset requests allowed per IP per 15 minutes
--   pwreset_email_max  reset requests allowed per email per 15 minutes
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('pwreset_enabled',   '1', 0),
    ('pwreset_ip_max',    '5', 0),
    ('pwreset_email_max', '3', 0);
