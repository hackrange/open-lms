-- =============================================================================
-- LMS Platform - migration 1.0.34: TOTP replay protection (fixes F-10)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Records the last
-- accepted TOTP time-step counter per user so a code cannot be replayed within
-- its validity window (RFC 6238 single-use). NULL means none accepted yet.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS totp_last_counter BIGINT NULL AFTER totp_enabled;
