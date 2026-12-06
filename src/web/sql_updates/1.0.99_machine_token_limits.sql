-- =============================================================================
-- 1.0.99  Optional limits on machine credentials
-- Author: Tim Rice
--
-- API keys and provisioning (SCIM) tokens were valid from anywhere, forever.
-- Each can now carry a list of source addresses it may be used from and an
-- expiry time.  Both are optional; existing keys keep working unchanged.
-- Datetimes are UTC.
-- =============================================================================
ALTER TABLE api_tokens  ADD COLUMN IF NOT EXISTS allowed_ips VARCHAR(500) NULL;
ALTER TABLE api_tokens  ADD COLUMN IF NOT EXISTS expires_at  DATETIME NULL;
ALTER TABLE scim_tokens ADD COLUMN IF NOT EXISTS allowed_ips VARCHAR(500) NULL;
ALTER TABLE scim_tokens ADD COLUMN IF NOT EXISTS expires_at  DATETIME NULL;
