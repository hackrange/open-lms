-- =============================================================================
-- LMS Platform - migration 1.0.89: rename a student mailbox
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The Student Mailboxes tab's Rename form posts new_address on the existing
-- Integrations page; the positive WAF model refuses any parameter it has not
-- been told about.
-- =============================================================================
SET NAMES utf8mb4;

UPDATE waf_allowlist
   SET params = CONCAT(params, ',new_address')
 WHERE path = '/admin/integrations.php'
   AND FIND_IN_SET('new_address', params) = 0;
