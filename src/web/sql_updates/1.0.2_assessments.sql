-- =============================================================================
-- LMS Platform - migration 1.1.0: assessments (Quiz, Exam, Survey, Assignment)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds the assessment
-- tables used by the graded lesson types. Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS assessment_questions (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    lesson_id  BIGINT UNSIGNED NOT NULL,
    qtype      ENUM('single_choice','multiple_choice','true_false','short_text','essay') NOT NULL,
    prompt     TEXT NOT NULL,
    points     DECIMAL(6,2) NOT NULL DEFAULT 1.00,
    position   INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_aq_lesson (lesson_id, position),
    CONSTRAINT fk_aq_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assessment_options (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id BIGINT UNSIGNED NOT NULL,
    label       VARCHAR(500) NOT NULL,
    is_correct  TINYINT(1) NOT NULL DEFAULT 0,
    position    INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_ao_question (question_id, position),
    CONSTRAINT fk_ao_question FOREIGN KEY (question_id) REFERENCES assessment_questions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assessment_submissions (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    lesson_id    BIGINT UNSIGNED NOT NULL,
    course_id    BIGINT UNSIGNED NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    attempt_no   INT UNSIGNED NOT NULL DEFAULT 1,
    status       ENUM('in_progress','submitted','graded') NOT NULL DEFAULT 'in_progress',
    score        DECIMAL(7,2) NULL,
    max_score    DECIMAL(7,2) NULL,
    submitted_at DATETIME NULL,
    graded_at    DATETIME NULL,
    graded_by    BIGINT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_as_lesson_user (lesson_id, user_id),
    KEY idx_as_course (course_id),
    CONSTRAINT fk_as_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE,
    CONSTRAINT fk_as_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_as_user   FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assessment_answers (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id      BIGINT UNSIGNED NOT NULL,
    question_id        BIGINT UNSIGNED NOT NULL,
    selected_option_ids VARCHAR(255) NULL,   -- comma-separated option ids for choice types
    answer_text        TEXT NULL,            -- short_text / essay / assignment text
    answer_media_id    BIGINT UNSIGNED NULL, -- uploaded file for assignment answers
    points_awarded     DECIMAL(6,2) NULL,
    is_correct         TINYINT(1) NULL,
    feedback           TEXT NULL,
    PRIMARY KEY (id),
    KEY idx_aa_submission (submission_id),
    KEY idx_aa_question (question_id),
    CONSTRAINT fk_aa_submission FOREIGN KEY (submission_id) REFERENCES assessment_submissions (id) ON DELETE CASCADE,
    CONSTRAINT fk_aa_question   FOREIGN KEY (question_id) REFERENCES assessment_questions (id) ON DELETE CASCADE,
    CONSTRAINT fk_aa_media      FOREIGN KEY (answer_media_id) REFERENCES media_assets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
