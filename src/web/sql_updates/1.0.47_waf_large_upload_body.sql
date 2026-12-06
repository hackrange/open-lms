-- Large media uploads were rejected by the WAF with a 500 long before the
-- application saw them.  ModSecurity enforces SecRequestBodyLimit (128 MB) in
-- the request body PROCESSOR, not as a rule, so the existing
-- ctl:ruleEngine=DetectionOnly exceptions for these paths did not exempt them.
-- A 647 MB upload logged "Request body (Content-Length) is larger than the
-- configured limit (134217728)" and returned 500, which the UI surfaced as the
-- generic "Upload failed." PHP itself was configured for 4 GB and the app caps
-- uploads at 3 GB, so the WAF was the only thing in the way.
--
-- ctl:requestBodyAccess=Off tells ModSecurity not to buffer the body on these
-- paths at all.  That is the right call rather than raising SecRequestBodyLimit,
-- which would make the WAF spool multi-gigabyte uploads to disk on every post.
-- These paths are already authenticated, CSRF protected, and detect-only, and
-- the application validates the MIME type and size of what it stores.
--
-- INSERT IGNORE so it seeds fresh installs without disturbing an admin's edits.
INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11014, 'beginsWith', '/admin/media.php', 'ctl:requestBodyAccess=Off', 1,
   'Media library uploads can be gigabytes; do not buffer the body in the WAF', 'default', 1),
  (11015, 'beginsWith', '/lessons/edit.php', 'ctl:requestBodyAccess=Off', 1,
   'Lesson editor attaches media inline; same large-body exemption', 'default', 1),
  (11016, 'beginsWith', '/admin/backup.php', 'ctl:requestBodyAccess=Off', 1,
   'Backup restore uploads a full archive; same large-body exemption', 'default', 1);
