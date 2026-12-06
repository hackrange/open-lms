-- =============================================================================
-- LMS Platform - migration 1.0.82: web push notifications
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Four tables, one per job.
--
-- push_subscriptions holds what a browser hands us when somebody turns
-- notifications on: an endpoint at their push service plus the two keys that
-- would encrypt a payload. We send no payload today, so the keys are unused,
-- but a subscription cannot be re-created without asking the person again and
-- storing them now keeps that door open. The endpoint is the identity, and it
-- can run past any sane index length, so the unique key is over its sha256.
--
-- push_prefs is the opt-in, per source. Absent means off: nobody is notified
-- because a default said so.
--
-- push_poll_state remembers how far the poller has read for one person and one
-- source, so a message is announced once rather than on every pass.
--
-- push_queue is what the notification will actually say. The push itself
-- carries nothing, so the service worker wakes and fetches from here. Subjects
-- and sender names therefore never reach Apple, Google or Mozilla at all, and
-- the row is the only copy.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS push_subscriptions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       BIGINT UNSIGNED NOT NULL,
    endpoint_hash CHAR(64)        NOT NULL,
    endpoint      TEXT            NOT NULL,
    p256dh        VARCHAR(255)    NOT NULL DEFAULT '',
    auth_secret   VARCHAR(255)    NOT NULL DEFAULT '',
    user_agent    VARCHAR(255)    NOT NULL DEFAULT '',
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_sent_at  DATETIME        NULL,
    failures      INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_push_endpoint (endpoint_hash),
    KEY idx_push_sub_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_prefs (
    user_id     BIGINT UNSIGNED NOT NULL,
    discussions TINYINT(1)      NOT NULL DEFAULT 0,
    email       TINYINT(1)      NOT NULL DEFAULT 0,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_poll_state (
    user_id      BIGINT UNSIGNED NOT NULL,
    source       VARCHAR(64)     NOT NULL,
    last_item_id VARCHAR(255)    NOT NULL DEFAULT '',
    last_item_at DATETIME        NULL,
    checked_at   DATETIME        NULL,
    PRIMARY KEY (user_id, source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_queue (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    kind         VARCHAR(32)     NOT NULL,
    title        VARCHAR(255)    NOT NULL,
    body         VARCHAR(500)    NOT NULL DEFAULT '',
    url          VARCHAR(500)    NOT NULL DEFAULT '/index.php',
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delivered_at DATETIME        NULL,
    PRIMARY KEY (id),
    KEY idx_push_queue_user (user_id, delivered_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
