-- =============================================================================
-- LMS Platform - migration 1.0.25: signup email-enumeration protection defaults
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Seeds the default
-- configuration for signup enumeration throttling so it is ON out of the box:
-- after a small number of signup attempts from one IP, that IP is blocked for a
-- few minutes. Configurable in Administration -> Lockdown. INSERT IGNORE leaves
-- any admin-changed values untouched.
--
--   signup_enum_protection    '1' = enabled
--   signup_enum_max_attempts  attempts allowed per IP before the block (2)
--   signup_enum_block_seconds  block duration in seconds (300 = 5 minutes)
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('signup_enum_protection',   '1',   0),
    ('signup_enum_max_attempts', '2',   0),
    ('signup_enum_block_seconds', '300', 0);
