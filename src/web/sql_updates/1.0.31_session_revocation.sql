-- =============================================================================
-- LMS Platform - migration 1.0.31: server-side session revocation (fixes F-01)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a per-user
-- "sessions valid after" cutoff. Any authenticated session whose login time
-- predates this cutoff is rejected on the next request, which lets a password
-- change or reset actually revoke sessions that were established earlier
-- (file-based PHP sessions cannot be revoked by deleting metadata rows alone).
-- NULL means no cutoff, so existing sessions are unaffected until the next
-- credential change.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS sessions_valid_after DATETIME NULL AFTER password_hash;
