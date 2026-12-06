-- =============================================================================
-- LMS Platform - migration 1.0.33: bind single sign-on to an immutable subject
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds sso_subject,
-- the identity provider's stable identifier for the user (OIDC oid/sub, SAML
-- NameID). Single sign-on now matches on this immutable id rather than the
-- mutable email, and refuses to auto-link to a local (password) account. The
-- unique index allows many NULLs but keeps non-null subjects unique.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS sso_subject VARCHAR(255) NULL AFTER auth_source;

ALTER TABLE users
    ADD UNIQUE INDEX IF NOT EXISTS uq_users_sso_subject (sso_subject);

-- The auth_source enum never included 'oidc', so genuinely new OIDC users could
-- not be provisioned (every OIDC login matched an existing account by email).
-- Add it so OIDC accounts are labeled correctly.
ALTER TABLE users
    MODIFY auth_source ENUM('local','saml','oidc','scim') NOT NULL DEFAULT 'local';

-- Accounts that have completed an OIDC sign-in (they hold a delegated Graph
-- token) are genuine single sign-on users. Label them 'oidc' so the new
-- refuse-to-link-single-sign-on-to-a-local-account guard does not lock them out.
-- They keep their password, so local sign-in still works as a fallback.
UPDATE users
   SET auth_source = 'oidc'
 WHERE auth_source = 'local'
   AND id IN (SELECT user_id FROM user_graph_tokens);
