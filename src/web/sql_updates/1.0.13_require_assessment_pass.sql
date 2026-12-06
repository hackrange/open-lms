-- =============================================================================
-- LMS Platform - migration 1.0.13: require assessment pass for completion
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a per-course
-- toggle so a course only counts as complete (and only issues its certificate)
-- once the learner has passed its graded assessments (quiz/exam), on top of
-- finishing every lesson. Off by default; existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS require_assessment_pass TINYINT(1) NOT NULL DEFAULT 0;
