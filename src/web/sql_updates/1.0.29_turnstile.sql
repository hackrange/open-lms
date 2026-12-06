-- =============================================================================
-- LMS Platform - migration 1.0.29: Cloudflare Turnstile (CAPTCHA) settings
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Seeds Turnstile
-- config off by default; an admin enables it and pastes the keys in Lockdown.
-- The secret becomes is_encrypted once saved through Settings::set().
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('turnstile_enabled',    '0', 0),
    ('turnstile_site_key',   '',  0),
    ('turnstile_secret_key', '',  0);
