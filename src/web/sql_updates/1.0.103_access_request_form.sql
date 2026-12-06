-- =============================================================================
-- 1.0.103  Editable application form for course access requests
-- Author: Tim Rice
--
-- Idempotent.  Each course that takes access requests can define its own
-- questions.  A course with access_form_custom = 0 has no rows here and is
-- shown the built-in default form.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS course_access_questions (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id  BIGINT UNSIGNED NOT NULL,
    position   INT UNSIGNED NOT NULL DEFAULT 0,
    qkey       VARCHAR(32) NOT NULL,                    -- stable key the answers are stored under
    section    VARCHAR(120) NOT NULL DEFAULT '',        -- optional heading shared by neighboring questions
    label      VARCHAR(300) NOT NULL,
    help       VARCHAR(500) NOT NULL DEFAULT '',
    qtype      VARCHAR(16) NOT NULL DEFAULT 'text',     -- text, textarea, choice, multi, scale, yesno
    choices    TEXT NULL,                               -- json list, choice and multi only
    required   TINYINT(1) NOT NULL DEFAULT 1,
    enabled    TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_caq_course_key (course_id, qkey),
    KEY idx_caq_course_position (course_id, position),
    CONSTRAINT fk_caq_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS access_form_custom TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_access_request;

-- The questions as they were asked, kept with each application.  NULL marks an
-- application from before the form was editable.
ALTER TABLE course_access_requests
    ADD COLUMN IF NOT EXISTS form_snapshot LONGTEXT NULL AFTER answers;
