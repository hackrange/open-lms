-- =============================================================================
-- LMS Platform - migration 1.0.66: remember where a learner left off in a
--                                  course discussion
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- The Discussion button carries an unread bubble, but until now it could only
-- count messages that happened to arrive while the page sat open, and it was
-- cleared again the moment the panel scrolled into view. Someone who left and
-- came back the next day was told nothing, which is exactly when they most
-- needed telling.
--
-- One row per learner per course records the moment they last looked at the
-- discussion. The count is then simply everything said after that instant,
-- their own messages excepted, and it survives sign-out, another browser, and
-- the pop-out window. Nothing about the conversation itself is stored here:
-- the messages stay in Teams and are read live from Graph.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS course_discussion_reads (
    user_id      BIGINT UNSIGNED NOT NULL,
    course_id    BIGINT UNSIGNED NOT NULL,
    last_read_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, course_id),
    KEY idx_cdr_course (course_id),
    CONSTRAINT fk_cdr_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE,
    CONSTRAINT fk_cdr_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
