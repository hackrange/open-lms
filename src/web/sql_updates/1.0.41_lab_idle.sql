-- Idle-timeout for disposable labs: how many minutes of no heartbeat before the
-- lab is reaped. Set per lab from the lesson config; the lab page heartbeats to
-- keep last_seen_at fresh while it is open.
-- Author: Tim Rice
ALTER TABLE guac_lab_tickets ADD COLUMN IF NOT EXISTS idle_minutes INT UNSIGNED NOT NULL DEFAULT 10;
