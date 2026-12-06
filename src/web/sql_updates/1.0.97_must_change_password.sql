-- =============================================================================
-- 1.0.97  Password change required at next sign-in
-- Author: Tim Rice
--
-- The first administrator is created with a generated password that the
-- installer shows on screen.  This flag sends that account to the Change
-- password form before anything else, so the generated password does not stay
-- in use.  It is cleared when the password is changed or reset.
-- =============================================================================
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;
