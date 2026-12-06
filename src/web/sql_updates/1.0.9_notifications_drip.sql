-- =============================================================================
-- LMS Platform - migration 1.0.9: email notifications queue and drip scheduling
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds a durable email
-- queue (sent by the cron worker) and a per-chapter drip delay. Existing data is
-- untouched.
-- =============================================================================
SET NAMES utf8mb4;

-- Outbound email queue. Transactional and reminder messages are enqueued by the
-- app and delivered by cron/process-queue.php, so web requests never block on
-- SMTP and failed sends retry. A non-null dedupe_key makes an enqueue idempotent.
CREATE TABLE IF NOT EXISTS email_queue (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    to_email    VARCHAR(255) NOT NULL,
    to_name     VARCHAR(255) NOT NULL DEFAULT '',
    subject     VARCHAR(255) NOT NULL,
    body_html   MEDIUMTEXT NOT NULL,
    status      ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
    attempts    INT UNSIGNED NOT NULL DEFAULT 0,
    last_error  VARCHAR(500) NULL,
    dedupe_key  VARCHAR(191) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at     DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_eq_status (status, id),
    UNIQUE KEY uq_eq_dedupe (dedupe_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drip release: a chapter unlocks this many days after a learner gains access to
-- the course. 0 means immediately available (the default).
ALTER TABLE course_chapters
    ADD COLUMN IF NOT EXISTS drip_days INT UNSIGNED NOT NULL DEFAULT 0 AFTER position;
