-- =============================================================================
-- LMS Platform - migration 1.0.92: push notifications for chat
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds the chat
-- opt-in beside discussions and email. ChatService::applyReport() pushes when
-- the chat bridge reports a channel's unread count going up for someone who
-- turned this on. A user with no push_prefs row gets PushService's defaults
-- (all on); a saved row is their own choice. The column defaults to 1 so the
-- rows saved before chat existed start with chat on, since nobody chose it off.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE push_prefs
    ADD COLUMN IF NOT EXISTS chat TINYINT(1) NOT NULL DEFAULT 1 AFTER email;
