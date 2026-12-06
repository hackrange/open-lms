-- =============================================================================
-- 1.0.104  Let applicants describe technical experience on the access request form
-- Author: Tim Rice
--
-- Idempotent.  An applicant to a security course quotes commands and payloads.
-- The page is authenticated and CSRF protected, answers are validated by type
-- and length and escaped on output, so the attack rules only log on this path.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11032, 'streq', '/courses/request-access.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Access request answers quote commands on a security platform', 'default', 1);
