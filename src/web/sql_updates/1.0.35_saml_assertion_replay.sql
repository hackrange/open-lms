-- =============================================================================
-- LMS Platform - migration 1.0.35: SAML assertion replay cache (fixes F-12)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Records consumed
-- SAML assertion IDs so a captured signed Response cannot be replayed within its
-- NotOnOrAfter window. Rows are pruned after they expire.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS saml_used_assertions (
    assertion_id VARCHAR(255) NOT NULL,
    expires_at   DATETIME     NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (assertion_id),
    KEY idx_saml_assert_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
