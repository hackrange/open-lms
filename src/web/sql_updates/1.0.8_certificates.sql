-- =============================================================================
-- LMS Platform - migration 1.0.8: course completion and certificates
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Records when a user
-- finishes a course and issues a certificate serial. Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS course_completions (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    course_id    BIGINT UNSIGNED NOT NULL,
    serial       VARCHAR(40) NOT NULL,
    completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cc_user_course (user_id, course_id),
    UNIQUE KEY uq_cc_serial (serial),
    CONSTRAINT fk_cc_user   FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_cc_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS issues_certificate TINYINT(1) NOT NULL DEFAULT 1 AFTER visibility;
