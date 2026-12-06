-- =============================================================================
-- LMS Platform - migration 1.0.21: opaque public id for lessons
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a non-guessable
-- public id to lessons so lesson URLs use it instead of the sequential id.
-- Filled in lazily by the app. Access remains authorization-checked.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE lessons
    ADD COLUMN IF NOT EXISTS public_id VARCHAR(64) NULL;
