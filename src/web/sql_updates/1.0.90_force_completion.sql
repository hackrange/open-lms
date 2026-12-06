-- =============================================================================
-- LMS Platform - migration 1.0.90: administrators can force a course complete
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The user editor's Force completion form posts completed_on on the existing
-- /admin/users.php; the positive WAF model refuses any parameter it has not
-- been told about.
-- =============================================================================
SET NAMES utf8mb4;

UPDATE waf_allowlist
   SET params = CONCAT(params, ',completed_on')
 WHERE path = '/admin/users.php'
   AND FIND_IN_SET('completed_on', params) = 0;
