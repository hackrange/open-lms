-- =============================================================================
-- LMS Platform - migration 1.0.88: "keep me signed in on this device"
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- One row per remembered device. The cookie carries "selector:validator"; the
-- selector finds the row and only a sha256 of the validator is stored, so a
-- copy of this table signs nobody in. The validator is replaced each time the
-- device signs back in; the previous hash is honored for a minute so two
-- requests racing on the old cookie do not read as theft.
--
-- expires_at is fixed at sign-in: a remembered device asks for the password
-- (and second factor) again when it runs out, however often it is used.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS remember_tokens (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    selector       CHAR(24)        NOT NULL,
    validator_hash CHAR(64)        NOT NULL,
    prev_hash      CHAR(64)        NULL,
    rotated_at     DATETIME        NULL,
    ip_address     VARCHAR(45)     NOT NULL DEFAULT '',
    user_agent     VARCHAR(255)    NOT NULL DEFAULT '',
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at   DATETIME        NULL,
    expires_at     DATETIME        NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_remember_selector (selector),
    KEY idx_remember_user (user_id),
    KEY idx_remember_expires (expires_at),
    CONSTRAINT fk_remember_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How long a remembered device stays signed in. 0 turns the option off.
INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted)
VALUES ('remember_device_days', '30', 0);

-- The sign-in form's new checkbox and the Lockdown setting for it.
UPDATE waf_allowlist
   SET params = CONCAT(params, ',remember')
 WHERE path = '/auth/login.php'
   AND CONCAT(',', params, ',') NOT LIKE '%,remember,%';

UPDATE waf_allowlist
   SET params = CONCAT(params, ',remember_days')
 WHERE path = '/admin/lockdown.php'
   AND CONCAT(',', params, ',') NOT LIKE '%,remember_days,%';
