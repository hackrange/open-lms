-- =============================================================================
-- LMS Platform - migration 1.0.72: what counts as being present
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The rules deciding when somebody counts as here were constants in the page
-- script and the heartbeat endpoint, which meant a rebuild to change how a
-- cohort's study time is measured. They are instance settings now, edited in
-- Lockdown -> Time counted, and seeded here so the behaviour is defined the
-- moment this lands rather than on the first visit to that page.
--
-- These are the same values the code already ran on, so nothing changes for an
-- instance that leaves them alone:
--   activity_window_minutes    silence that still counts as present
--   activity_console_minutes   the same, inside a lab console we cannot see into
--   activity_beat_seconds      how often a browser in use reports in
--   activity_count_media       whether a playing video counts on its own
--
-- The cap on what one gap may be worth is deliberately absent: it is derived
-- from the reporting interval (three of them) so the two cannot be put out of
-- step by hand. See includes/classes/ActivitySettings.php.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('activity_window_minutes',  '5',  0),
    ('activity_console_minutes', '15', 0),
    ('activity_beat_seconds',    '60', 0),
    ('activity_count_media',     '1',  0);
