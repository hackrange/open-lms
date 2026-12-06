-- =============================================================================
-- LMS Platform - migration 1.0.85: unread count on each student mailbox
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- mailbox-sync asks the mailbox broker for the number of unseen messages in
-- each mailbox's INBOX (Dovecot's own count) and stores it here for the Email
-- bubble in the sidebar. NULL means not known yet. Derived data only.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE user_mailboxes
    ADD COLUMN IF NOT EXISTS unread    INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS unread_at DATETIME     NULL;
