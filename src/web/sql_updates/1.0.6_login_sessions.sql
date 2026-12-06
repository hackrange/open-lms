-- =============================================================================
-- LMS Platform - migration 1.5.0: durable login session history
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Unlike the sessions
-- table (which is deleted on logout), this history is retained so engagement
-- reports can show time spent and where users signed in from. Existing data is
-- untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS login_sessions (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    session_id   VARCHAR(128) NULL,
    ip_address   VARCHAR(45) NULL,
    user_agent   VARCHAR(255) NULL,
    started_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ended_at     DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_ls_user (user_id, started_at),
    KEY idx_ls_started (started_at),
    CONSTRAINT fk_ls_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
