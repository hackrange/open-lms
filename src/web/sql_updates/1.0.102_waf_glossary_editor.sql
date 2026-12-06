-- =============================================================================
-- 1.0.102  Let the glossary editor save security sample text
-- Author: Tim Rice
--
-- Idempotent.  A definition in a security course quotes payloads, like the
-- lesson and course editors (1.0.10) and flashcards (1.0.73).  The page is
-- authenticated and CSRF protected and the text is escaped on output, so the
-- attack rules only log on this path.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11031, 'beginsWith', '/courses/glossary-edit.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Glossary definitions quote payloads on a security platform', 'default', 1);
