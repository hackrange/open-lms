-- =============================================================================
-- LMS Platform - migration 1.0.71: active session time, and session settings
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Time in the system was measured from sign-in to the last request the browser
-- happened to make, so a whole idle stretch counted as study: sign in, walk
-- away for three hours, click once before the session lapses, and the three
-- hours counted. active_seconds is accumulated instead, in short capped steps,
-- by heartbeat.php, which only reports while somebody is actually there.
--
-- Existing rows are backfilled with the old start-to-last-seen figure, capped at
-- twelve hours the way the leaderboard and the badges already capped it, so no
-- learner's earned time or badges reset. That backfill only matches rows still
-- sitting at zero; if this file were ever re-run by hand, sessions recorded
-- since would take the old, idle-inclusive figure. It runs once by md5, so that
-- means a deliberate re-run, not a boot.
--
-- The three timings move from config.php (baked into the container, one value
-- for everybody) to instance settings an administrator can edit in Lockdown.
-- Seeded here so behaviour is defined the moment this lands rather than on the
-- first visit to the settings page.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE login_sessions
    ADD COLUMN IF NOT EXISTS active_seconds INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_seen_at;

UPDATE login_sessions
   SET active_seconds = LEAST(TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, last_seen_at)), 43200)
 WHERE active_seconds = 0;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('session_idle_minutes',   '120', 0),
    ('session_absolute_hours', '12',  0),
    ('session_rotate_minutes', '30',  0);
