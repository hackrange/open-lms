-- =============================================================================
-- LMS Platform - migration 1.0.74: the draft endpoint posts a message too
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- mail-draft.php saves what somebody is in the middle of writing, so it posts
-- the same rich text mail-send.php does and the CRS would score it the same way
-- and refuse it. The path itself is already allowed, since the positive model
-- matches /mail*.php as a family, but being allowed to arrive is not the same as
-- being allowed to carry markup.
--
-- Added with the endpoint rather than after somebody's half-written message
-- failed to save: see 1.0.73, which was written the other way round.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11026, 'beginsWith', '/mail-draft.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Draft autosave posts rich text', 'default', 1);
