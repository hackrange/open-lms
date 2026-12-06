-- =============================================================================
-- LMS Platform - migration 1.0.81: student mailboxes on the school mail domain
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Every user gets an
-- address on one mail domain (example.net) whose password is their LMS
-- password. cron/mailbox-sync.php reconciles this table with the mail server
-- through the mailbox broker; this table is the LMS's record of who owns which
-- address and what it last pushed.
-- =============================================================================
SET NAMES utf8mb4;

-- One row per user that has, or is waiting for, a mailbox. No foreign key on
-- purpose: when a user is deleted the row must survive so the sync can disable
-- the mailbox it left behind (orphaned rows are disabled, never deleted).
CREATE TABLE IF NOT EXISTS user_mailboxes (
    user_id             BIGINT UNSIGNED NOT NULL,
    address             VARCHAR(255) NULL,
    status              ENUM('pending','active','disabled','held','error','orphaned') NOT NULL DEFAULT 'pending',
    origin              ENUM('created','linked') NULL,
    hold_reason         VARCHAR(255) NULL,
    -- For a held user, the existing mailbox whose name matched theirs, so an
    -- administrator who knows it is theirs can link it in one click.
    suggested_address   VARCHAR(255) NULL,
    -- sha256 of what was last pushed (password hash, name, active), so a pass
    -- sends only the users whose state actually changed.
    pushed_fingerprint  CHAR(64) NULL,
    last_synced_at      DATETIME NULL,
    last_error          VARCHAR(500) NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_um_address (address),
    KEY idx_um_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Off until an administrator has entered the broker URL and token and reviewed
-- the dry run: the first pass rewrites the password of every linked mailbox.
INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('mailbox_sync_enabled', '0', 0),
    -- The mail domain, the organization's own domain, and the broker and
    -- webmail addresses are all entered on the Student Mailboxes tab.
    ('mailbox_domain',       '', 0),
    ('mailbox_org_domain',   '', 0),
    ('mailbox_broker_url',   '', 0),
    ('mailbox_webmail_url',  '', 0);

-- The Student Mailboxes tab posts these on the existing Integrations page.
UPDATE waf_allowlist
   SET params = CONCAT(params, ',broker_url,broker_token,webmail_url,mail_domain,user_id,address,preview,confirm_phrase')
 WHERE path = '/admin/integrations.php'
   AND params NOT LIKE '%broker_url%';

-- For installs that created the table before the column existed.
ALTER TABLE user_mailboxes
    ADD COLUMN IF NOT EXISTS suggested_address VARCHAR(255) NULL AFTER hold_reason;
