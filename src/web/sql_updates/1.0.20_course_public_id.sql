-- =============================================================================
-- LMS Platform - migration 1.0.20: opaque public id for courses
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a non-guessable
-- public id to courses so learner-facing URLs use it instead of the sequential
-- course id. Filled in lazily by the app. Access remains authorization-checked.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS public_id VARCHAR(64) NULL;
