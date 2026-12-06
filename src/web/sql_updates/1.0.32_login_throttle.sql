-- =============================================================================
-- LMS Platform - migration 1.0.32: per-IP login throttle defaults (fixes F-04)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Seeds the per-IP
-- login rate limit so credential stuffing and password spray are throttled at
-- the source IP (the per-account lockout does not stop spray across many
-- accounts). Configurable in Administration -> Lockdown.
--
--   login_ip_max      failed sign-ins per IP before that IP is blocked
--   login_ip_minutes  block duration and counting window, in minutes
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('login_ip_max',     '20', 0),
    ('login_ip_minutes', '15', 0);
