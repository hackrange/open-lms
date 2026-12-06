-- =============================================================================
-- LMS Platform - migration 1.0.16: OpenID Connect (Entra ID / O365) SSO config
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Single-row config
-- table (id = 1) for signing in with Microsoft Entra ID via OIDC, alongside the
-- existing SAML support. The client secret is stored encrypted by the app.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS oidc_config (
    id                TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
    is_enabled        TINYINT(1) NOT NULL DEFAULT 0,
    tenant_id         VARCHAR(255) NOT NULL DEFAULT '',
    client_id         VARCHAR(255) NOT NULL DEFAULT '',
    client_secret_enc TEXT NULL,
    button_label      VARCHAR(100) NOT NULL DEFAULT 'Sign in with Microsoft',
    default_role      VARCHAR(64) NOT NULL DEFAULT 'student',
    auto_activate     TINYINT(1) NOT NULL DEFAULT 1,
    scopes            VARCHAR(255) NOT NULL DEFAULT 'openid profile email User.Read',
    attribute_mapping TEXT NULL,
    created_at        DATETIME NOT NULL DEFAULT current_timestamp(),
    updated_at        DATETIME NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO oidc_config (id) VALUES (1);
