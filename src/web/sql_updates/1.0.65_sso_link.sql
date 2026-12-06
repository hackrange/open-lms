-- =============================================================================
-- LMS Platform - migration 1.0.65: let an administrator link single sign-on
--                                  to an existing password account
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Since 1.0.33 single sign-on refuses to auto-link to a local (password)
-- account, because silently adopting one would bypass its password and second
-- factor. The refusal message tells the learner to ask an administrator to
-- enable single sign-on for the account, but nothing in the product could
-- actually grant that. This column is the grant.
--
-- sso_link names the provider an administrator has authorized for a local
-- account: 'oidc' or 'saml'. NULL (the default, and the state of every existing
-- row) means password only, so the refusal behaves exactly as before for every
-- account nobody has deliberately linked.
--
-- The account keeps auth_source = 'local' once linked, which is the point: its
-- password, password reset, and TOTP all continue to work, and the learner may
-- sign in either way. auth_source stays the account's ORIGIN; sso_link is the
-- separate question of which identity provider may also vouch for it.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS sso_link ENUM('oidc','saml') NULL AFTER sso_subject;
