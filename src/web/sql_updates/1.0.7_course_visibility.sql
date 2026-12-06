-- =============================================================================
-- LMS Platform - migration 1.6.0: course visibility
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a visibility
-- mode so a published course can be open to all signed-in users, or restricted
-- to enrolled users and assigned groups (the default). Existing data is
-- untouched (existing courses stay restricted).
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS visibility ENUM('restricted','all_users') NOT NULL DEFAULT 'restricted' AFTER status;
