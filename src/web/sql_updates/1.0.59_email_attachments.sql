-- File attachments for queued email. One message's files are recorded as a JSON
-- list of {path, name, mime, size}; the files themselves live outside the web
-- root beside the other uploads, and are removed once no queued row still
-- refers to them.
--
-- Only the group message composer attaches anything today: transactional mail
-- (enrollment, approval, reminders) leaves this NULL and is unaffected.
ALTER TABLE email_queue
    ADD COLUMN IF NOT EXISTS attachments TEXT NULL AFTER body_html;
