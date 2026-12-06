-- =============================================================================
-- LMS Platform - migration 1.0.67: let a course close its enrollment window
--                                  without hiding the course
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- A course that has filled its seats had only two settings, both wrong for the
-- situation: leave enrollment open and take people it cannot seat, or turn
-- self-enrollment off entirely, which reads to a visitor as "this is not for
-- you" rather than "not yet". Neither says the true thing, which is come back
-- later.
--
-- enrollment_open is that third state. The course stays in the catalog with its
-- description intact, and someone who is not enrolled sees the message in place
-- of the button that would have taken them nowhere. Existing courses default to
-- 1, open, so nothing changes until somebody deliberately closes a window.
--
-- enrollment_closed_message holds the wording. NULL means use the built-in
-- sentence, so a course that never sets one still says something sensible, and
-- changing the default later reaches every course that never overrode it.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS enrollment_open TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_access_request,
    ADD COLUMN IF NOT EXISTS enrollment_closed_message TEXT NULL AFTER enrollment_open;
