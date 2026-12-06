-- =============================================================================
-- LMS Platform - migration 1.0.78: resumable media uploads
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- One row per upload in progress. The part file it names lives outside the web
-- root under a server-generated name and is never served; it becomes a media
-- asset only when the last piece lands and MediaService puts it through the same
-- checks a direct upload passes. Rows are short lived: they are deleted when the
-- upload finishes, when the author gives up, and when nobody has touched them
-- for a day.
--
-- The fingerprint is how a client recognizes its own file after a dropped
-- connection or a closed browser, so it is unique per author, not globally: two
-- people uploading the same video are two uploads.
--
-- The WAF rows are the other half. /media-upload.php carries the file itself, so
-- the body must not be buffered and scored by the CRS (the same exemption
-- /admin/media.php already has), and the positive security model has to know the
-- path or it answers 403 the moment it is enforcing again.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS media_upload_sessions (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id      CHAR(32)        NOT NULL,
    user_id        BIGINT UNSIGNED NOT NULL,
    fingerprint    VARCHAR(64)     NOT NULL,
    original_name  VARCHAR(255)    NOT NULL,
    size_bytes     BIGINT UNSIGNED NOT NULL,
    received_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    stored_name    VARCHAR(64)     NOT NULL,
    created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_media_upload_session_public (public_id),
    UNIQUE KEY uq_media_upload_session_owner (user_id, fingerprint),
    KEY idx_media_upload_session_stale (updated_at),
    CONSTRAINT fk_media_upload_session_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11029, 'beginsWith', '/media-upload.php', 'ctl:requestBodyAccess=Off', 1,
   'Resumable upload chunks are file bodies; do not buffer them in the WAF', 'default', 1);

INSERT INTO waf_allowlist (path, match_type, methods, params, check_params, source)
VALUES ('/media-upload.php', 'exact', 'POST', NULL, 0, 'baseline')
ON DUPLICATE KEY UPDATE methods = VALUES(methods);
