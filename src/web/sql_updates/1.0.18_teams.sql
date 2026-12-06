-- =============================================================================
-- LMS Platform - migration 1.0.18: Microsoft Teams integration
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. One designated Team
-- holds one channel per course (course_teams). Learners post as themselves, so a
-- per-user delegated Graph token (captured at OIDC sign-in, refreshed as needed)
-- is stored encrypted in user_graph_tokens.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS teams_config (
    id             TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
    is_enabled     TINYINT(1) NOT NULL DEFAULT 0,
    team_id        VARCHAR(255) NOT NULL DEFAULT '',
    channel_prefix VARCHAR(100) NOT NULL DEFAULT '',
    created_at     DATETIME NOT NULL DEFAULT current_timestamp(),
    updated_at     DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO teams_config (id) VALUES (1);

CREATE TABLE IF NOT EXISTS course_teams (
    course_id  BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    channel_id VARCHAR(255) NOT NULL,
    web_url    TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT current_timestamp(),
    CONSTRAINT fk_course_teams_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_graph_tokens (
    user_id           BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    access_token_enc  TEXT NULL,
    refresh_token_enc TEXT NULL,
    expires_at        DATETIME NULL,
    scopes            TEXT NULL,
    updated_at        DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    CONSTRAINT fk_user_graph_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
