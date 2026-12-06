-- =============================================================================
-- LMS Platform - migration 1.0.87: admins can mark a user's email verified
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
-- =============================================================================

-- The user editor posts the new toggle's value as "verified".
UPDATE waf_allowlist
   SET params = CONCAT(params, ',verified')
 WHERE path = '/admin/users.php'
   AND CONCAT(',', params, ',') NOT LIKE '%,verified,%';
