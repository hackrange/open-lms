-- =============================================================================
-- 1.0.105  Tie SAML responses to the sign-in this site started
-- Author: Tim Rice
--
-- Idempotent.  Off by default: a response must answer an AuthnRequest from
-- this browser.  Turn it on only when users start sign-in from the IdP portal.
-- =============================================================================
ALTER TABLE saml_config ADD COLUMN IF NOT EXISTS allow_idp_initiated TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_activate;
