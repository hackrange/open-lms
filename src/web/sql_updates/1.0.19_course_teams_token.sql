-- =============================================================================
-- LMS Platform - migration 1.0.19: opaque token for course discussions
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a non-guessable
-- token to each course's Teams channel mapping so discussion URLs use the token
-- instead of the sequential course id (defense in depth against enumeration;
-- access is still authorization-checked). Tokens are filled in lazily by the app.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE course_teams
    ADD COLUMN IF NOT EXISTS token VARCHAR(64) NULL;
