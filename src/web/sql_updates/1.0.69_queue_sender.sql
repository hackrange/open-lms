-- =============================================================================
-- LMS Platform - migration 1.0.69: let a queued message carry its own sender
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Every message left the platform as the one configured system address, which
-- is right for a password reset and wrong for a note an instructor wrote to
-- their own class. A student reading it saw the platform, and a reply went to
-- whoever happens to own the system mailbox rather than to the person who
-- taught them.
--
-- These three columns let one message say who it is from. NULL means the
-- configured sender, which is what every existing row means and what all the
-- automatic notifications continue to mean; only mail somebody actually typed
-- fills them in.
--
-- reply_to is stored separately from from_email on purpose. Whether a transport
-- will send AS another mailbox depends on permissions outside this application,
-- but a Reply-To is only a header and always works, so the two can degrade
-- independently.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE email_queue
    ADD COLUMN IF NOT EXISTS from_email VARCHAR(255) NULL AFTER to_name,
    ADD COLUMN IF NOT EXISTS from_name  VARCHAR(255) NULL AFTER from_email,
    ADD COLUMN IF NOT EXISTS reply_to   VARCHAR(255) NULL AFTER from_name;
