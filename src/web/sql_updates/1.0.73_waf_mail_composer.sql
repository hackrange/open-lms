-- =============================================================================
-- LMS Platform - migration 1.0.73: let the mail client and the discussion
-- composer post what they are for
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Sending mail from the built-in client returned "Could not send". The composer
-- is a rich text field, so what it posts is HTML by definition, and the CRS
-- scored a perfectly ordinary reply at 20 on its cross-site scripting rules and
-- refused it: markup in a parameter is exactly the shape of the attack those
-- rules exist to stop, and nothing in the request says whether the markup came
-- from an attacker or from somebody writing an email.
--
-- The lesson editor, the media library and the group message composer already
-- carry this pair of exceptions for the same reason (see 1.0.10, 1.0.47 and
-- 1.0.60). The mail client is the same case and was simply missed. The
-- signature editor and the discussion composer are too: a signature is markup,
-- and on a platform that teaches offensive security a discussion post routinely
-- quotes a payload. Flashcards likewise, where the whole point of a card may be
-- to hold the string an exploit uses.
--
-- These paths are authenticated and CSRF protected. What they post is passed
-- through HtmlSanitizer before it is stored or sent, and mail attachments are
-- checked for type and size against an allowlist, so the sanitizing that
-- matters happens in the application where the content is understood, not in a
-- rule that can only see a parameter.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11021, 'beginsWith', '/mail-send.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Mail composer posts rich text', 'default', 1),
  (11022, 'beginsWith', '/mail-send.php', 'ctl:requestBodyAccess=Off', 1,
   'Mail attachments are multipart uploads; do not buffer the body', 'default', 1),
  (11023, 'beginsWith', '/mail-signature.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'A signature is markup', 'default', 1),
  (11024, 'beginsWith', '/courses/teams-post.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'Discussion posts quote payloads on a security platform', 'default', 1),
  (11025, 'beginsWith', '/flashcard-add.php', 'ctl:ruleEngine=DetectionOnly', 1,
   'A flashcard may hold the string an exploit uses', 'default', 1);
