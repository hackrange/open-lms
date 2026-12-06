-- =============================================================================
-- LMS Platform - migration 1.0.15: per-question "required" flag
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a "required"
-- flag to assessment questions. It governs survey completion only: a survey is
-- complete once every question marked required has an answer (surveys are never
-- scored). Graded lessons ignore it. Existing questions default to required.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE assessment_questions
    ADD COLUMN IF NOT EXISTS required TINYINT(1) NOT NULL DEFAULT 1;
