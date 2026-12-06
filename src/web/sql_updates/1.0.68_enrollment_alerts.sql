-- =============================================================================
-- LMS Platform - migration 1.0.68: tell people when a full course reopens
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- Migration 1.0.67 gave a full course an honest thing to say: come back later.
-- The obvious next question from whoever reads it is when, and "check back"
-- puts the work on the person least able to do it. They have no way of knowing
-- the day a seat appears, so they either pester the catalog or forget the
-- course entirely.
--
-- One row per person per course records that they asked to be told. When an
-- author turns enrollment back on, everyone waiting is emailed once and the
-- rows are cleared, so the list never sends twice for the same reopening and
-- never grows into a mailing list nobody remembers subscribing to.
--
-- Both foreign keys cascade: a deleted course or a deleted account should take
-- its unanswered promises with it.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS course_enrollment_alerts (
    user_id    BIGINT UNSIGNED NOT NULL,
    course_id  BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, course_id),
    KEY idx_cea_course (course_id),
    CONSTRAINT fk_cea_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE,
    CONSTRAINT fk_cea_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
