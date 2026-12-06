-- The group message composer now posts instructor-authored HTML and file
-- attachments from two pages. Both look exactly like the attacks the CRS is
-- built to stop: markup in a parameter, and a multipart body. The lesson editor
-- and media library already carry the same pair of exceptions for the same
-- reason (see 1.0.10 and 1.0.47), so the composer's pages join them.
--
-- These paths are authenticated, CSRF protected, and restricted to users who
-- may already manage the course or the group. What they post is sanitized by
-- HtmlSanitizer before it becomes an email, and attachments are checked for
-- type and size against an allowlist before they are stored.
INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11017, 'beginsWith', '/courses/people.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Message composer posts rich text and attachments', 'default', 1),
  (11018, 'beginsWith', '/admin/groups.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Message composer posts rich text and attachments', 'default', 1),
  (11019, 'beginsWith', '/courses/people.php', 'ctl:requestBodyAccess=Off', 1,
   'Message attachments are multipart uploads; do not buffer the body', 'default', 1),
  (11020, 'beginsWith', '/admin/groups.php', 'ctl:requestBodyAccess=Off', 1,
   'Message attachments are multipart uploads; do not buffer the body', 'default', 1);

-- Keep the positive model's parameter lists honest for the two pages, so that
-- turning the allowlist on does not immediately break the composer. The People
-- page had only its GET parameter recorded; this states what it actually posts.
UPDATE waf_allowlist
   SET methods = 'GET,POST',
       params  = 'id,c,csrf_token,action,identifier,user_id,group_id,recipients,attachments,subject,body,request_id,decision,template_key,heading,button_label,is_enabled',
       check_params = 1
 WHERE path = '/courses/people.php';

UPDATE waf_allowlist
   SET params = CONCAT(params, ',recipients,attachments,chapters,days,chapter_id,drip_start_at')
 WHERE path = '/admin/groups.php'
   AND params NOT LIKE '%recipients%';
