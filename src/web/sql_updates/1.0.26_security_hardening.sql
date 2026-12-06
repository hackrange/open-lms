-- =============================================================================
-- LMS Platform - migration 1.0.26: signup throttle v2 + security alert defaults
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--   * signup_attempts logs (ip, email) so the signup throttle can count DISTINCT
--     addresses probed from an IP (targets enumeration, not a human's retries).
--   * Seeds defaults (on) for the distinct-email threshold, breached-password
--     screening, new-device and password-change alerts, and the TOTP nag.
-- INSERT IGNORE leaves any admin-changed values untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS signup_attempts (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip         VARCHAR(64)  NOT NULL,
    email      VARCHAR(255) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sa_ip_time (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('signup_enum_max_emails', '6',  0),   -- distinct emails per IP per hour before throttling
    ('password_hibp_check',    '1',  0),   -- reject known-breached passwords (HaveIBeenPwned)
    ('new_device_alert',       '1',  0),   -- email on sign-in from a new IP
    ('password_change_alert',  '1',  0),   -- email when a password changes
    ('totp_nag',               '1',  0),   -- nag local users to enable TOTP
    ('password_min_length',    '12', 0);   -- minimum password length (no complexity rules)
