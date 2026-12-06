-- =============================================================================
-- LMS Platform - migration 1.0.12: Guacamole lab reverse-proxy tickets
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Backs the reverse
-- proxy that routes each learner's lab session through the LMS webserver so the
-- browser never talks to the lab host directly and no token appears in the URL.
--
--   * guac_lab_tickets  - one short-lived opaque ticket per launch, mapping to
--                         the learner's backend host + a minted session token.
--                         Apache reads ticket -> host from a file the app writes
--                         from this table; the token is seeded into the client
--                         over a same-origin page, never the URL.
--   * guacamole_accounts gains a cached session token so repeat launches reuse a
--                         still-valid Guacamole session instead of re-running the
--                         one-time TOTP code on every click.
--
-- Secrets (auth token, cached session token) are encrypted by the application.
-- Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS guac_lab_tickets (
    ticket            CHAR(32) NOT NULL,
    user_id           BIGINT UNSIGNED NOT NULL,
    backend_host      VARCHAR(255) NOT NULL,
    auth_token_enc    TEXT NULL,
    guac_username     VARCHAR(255) NOT NULL DEFAULT '',
    data_source       VARCHAR(255) NOT NULL DEFAULT '',
    available_sources TEXT NULL,
    client_id         VARCHAR(255) NOT NULL DEFAULT '',
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at        DATETIME NOT NULL,
    PRIMARY KEY (ticket),
    KEY idx_guaclabticket_user (user_id),
    KEY idx_guaclabticket_expires (expires_at),
    CONSTRAINT fk_guaclabticket_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE guacamole_accounts
    ADD COLUMN IF NOT EXISTS session_token_enc   TEXT NULL,
    ADD COLUMN IF NOT EXISTS session_expires_at  DATETIME NULL;
