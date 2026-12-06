-- =============================================================================
-- LMS Platform - migration 1.0.83: course chat (Zulip) channels and accounts
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The LMS decides who belongs in which chat channel; a bridge running inside
-- the Zulip container fetches that from /api/chat-sync.php, applies it, and
-- posts back what it did. These two tables are the LMS half of that loop.
--
-- chat_channels is one private channel per student group (created by an admin
-- on the group's Discussion tab) or per course (created automatically for
-- students who are in no group). group_id / course_id go NULL when the group or
-- course is deleted, and the row stays so the bridge can archive the channel.
--
-- chat_accounts is the Zulip account behind one LMS user. It carries no foreign
-- key on purpose: a deleted LMS user must still be found here so the bridge can
-- deactivate them. pw_fingerprint is the sha256 of the LMS password hash last
-- applied in Zulip, so a hash is sent again only when the LMS password changes.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS chat_channels (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind            ENUM('group','course') NOT NULL,
    group_id        BIGINT UNSIGNED NULL,
    course_id       BIGINT UNSIGNED NULL,
    name            VARCHAR(60)     NOT NULL,
    description     VARCHAR(500)    NULL,
    status          ENUM('active','removed') NOT NULL DEFAULT 'active',
    zulip_stream_id INT UNSIGNED    NULL,
    last_error      VARCHAR(500)    NULL,
    synced_at       DATETIME        NULL,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chatch_group (group_id),
    UNIQUE KEY uq_chatch_course (course_id),
    CONSTRAINT fk_chatch_group   FOREIGN KEY (group_id)   REFERENCES student_groups (id) ON DELETE SET NULL,
    CONSTRAINT fk_chatch_course  FOREIGN KEY (course_id)  REFERENCES courses (id)        ON DELETE SET NULL,
    CONSTRAINT fk_chatch_creator FOREIGN KEY (created_by) REFERENCES users (id)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_accounts (
    user_id         BIGINT UNSIGNED NOT NULL,
    zulip_user_id   INT UNSIGNED    NULL,
    email           VARCHAR(255)    NOT NULL,
    pw_fingerprint  CHAR(64)        NULL,
    status          ENUM('active','deactivated','error') NOT NULL DEFAULT 'active',
    last_error      VARCHAR(500)    NULL,
    synced_at       DATETIME        NULL,
    PRIMARY KEY (user_id),
    KEY idx_chatacct_zulip (zulip_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
