-- =============================================================================
-- LMS Platform - migration 1.0.86: Office 365 unread counts for the sidebar
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- cron/ms-unread.php reads each Microsoft-connected user's unread Inbox count
-- and their unread Teams discussion messages per course every two minutes,
-- and keeps the numbers here for the bubbles on Email and Discussion, so no
-- page load waits on Graph. course_id is 0 for mail. Derived data only.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ms_unread (
    user_id    BIGINT UNSIGNED NOT NULL,
    source     ENUM('mail','teams') NOT NULL,
    course_id  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    unread     INT UNSIGNED    NOT NULL,
    checked_at DATETIME        NOT NULL,
    PRIMARY KEY (user_id, source, course_id),
    KEY idx_msunread_checked (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
