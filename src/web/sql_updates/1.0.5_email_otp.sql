-- =============================================================================
-- LMS Platform - migration 1.4.0: email verification codes (OTP)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds the email_otp
-- token type used for emailed signup verification codes. Existing data is
-- untouched (ADD is a superset of the existing enum values).
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE user_tokens
    MODIFY COLUMN type ENUM('email_verify','email_otp','password_reset') NOT NULL;
