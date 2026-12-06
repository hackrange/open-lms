-- Retries for outbound email. A send that fails used to be abandoned on the
-- spot, so a single hiccup at the mail provider silently cost someone their
-- password reset link. A failed message now waits out a backoff and is tried
-- again; only after the last attempt is it marked failed.
--
-- next_attempt_at is when the message becomes eligible again. NULL means "now",
-- which is what every message queued before this migration carries.
ALTER TABLE email_queue
    ADD COLUMN IF NOT EXISTS next_attempt_at DATETIME NULL AFTER last_error;

-- The worker's pick-up query is status + eligibility + id, so index that.
ALTER TABLE email_queue
    ADD INDEX IF NOT EXISTS idx_eq_ready (status, next_attempt_at, id);
