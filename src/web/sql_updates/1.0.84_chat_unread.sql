-- =============================================================================
-- LMS Platform - migration 1.0.84: unread chat counts for the sidebar
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The chat bridge counts each account's unread messages per LMS-managed
-- channel on every pass and reports the whole set; the LMS replaces this table
-- with it. A missing row means nothing unread. Derived data only: it can be
-- emptied at any time and refills on the next pass.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS chat_unread (
    user_id    BIGINT UNSIGNED NOT NULL,
    channel_id BIGINT UNSIGNED NOT NULL,
    unread     INT UNSIGNED    NOT NULL,
    PRIMARY KEY (user_id, channel_id),
    KEY idx_chatunread_channel (channel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
