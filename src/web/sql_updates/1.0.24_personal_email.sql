-- =============================================================================
-- LMS Platform - migration 1.0.24: personal (communications-only) email
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds an optional
-- personal_email used only for communications (group broadcasts, etc.). It is
-- NOT an authentication identity: login and SSO continue to match on `email`
-- only, so personal_email is intentionally not unique.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS personal_email VARCHAR(255) NULL AFTER email;
