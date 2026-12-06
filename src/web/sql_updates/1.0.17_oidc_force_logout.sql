-- =============================================================================
-- LMS Platform - migration 1.0.17: OIDC "force logout" toggle
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. When on (the
-- default), signing out of the LMS also ends the Microsoft session (OIDC
-- logout); when off, sign-out is local only and single sign-on logs the user
-- straight back in.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE oidc_config
    ADD COLUMN IF NOT EXISTS force_logout TINYINT(1) NOT NULL DEFAULT 1;
