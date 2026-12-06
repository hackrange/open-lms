-- =============================================================================
-- LMS Platform - migration 1.0.70: a learner's own mail preferences
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The in-LMS mail client is measured against Outlook on the web, and anyone who
-- cannot sign a message goes and uses Outlook instead. A signature is the first
-- of those everyday things, and it belongs to the person rather than the site,
-- so it lives here, one row per user, created the first time they write one.
--
-- The signature is sanitized HTML, held as the person typed it. Where it gets
-- placed differs by message kind, so the two "use it here" switches are kept
-- separate: many people want a signature on a new message but not repeated
-- under every one-line reply in a thread.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS user_mail_prefs (
    user_id           BIGINT UNSIGNED NOT NULL,
    signature_html    MEDIUMTEXT NULL,
    sign_new          TINYINT(1) NOT NULL DEFAULT 1,
    sign_reply        TINYINT(1) NOT NULL DEFAULT 1,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_ump_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
