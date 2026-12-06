-- =============================================================================
-- LMS Platform - migration 1.0.23: instructor-led meeting per student group
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds an optional
-- scheduled meeting to each student group. When meeting_url is set, members see
-- a "Scheduled Meeting" link in the Learning menu showing the day(s) and time
-- (US Eastern) that link to the meeting.
--
--   meeting_url   the join link (null/empty hides the feature for the group)
--   meeting_days  CSV of day codes in week order, e.g. "mon,thu"
--   meeting_time  local start time (interpreted/displayed as US Eastern)
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE student_groups
    ADD COLUMN IF NOT EXISTS meeting_url  VARCHAR(1024) NULL,
    ADD COLUMN IF NOT EXISTS meeting_days VARCHAR(40)   NULL,
    ADD COLUMN IF NOT EXISTS meeting_time TIME          NULL;
