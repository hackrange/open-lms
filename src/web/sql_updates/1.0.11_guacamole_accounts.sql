-- =============================================================================
-- LMS Platform - migration 1.0.11: per-user Guacamole lab accounts
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Stores each learner's
-- own Guacamole server, login, and optional TOTP secret (set by an administrator)
-- so lab lessons can sign the learner into their personal environment. The
-- password and TOTP secret are stored encrypted by the application, not here.
-- Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS guacamole_accounts (
    user_id         BIGINT UNSIGNED NOT NULL,
    base_url        VARCHAR(500) NOT NULL DEFAULT '',
    username        VARCHAR(255) NOT NULL DEFAULT '',
    password_enc    TEXT NULL,
    totp_secret_enc TEXT NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_guacacct_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
