-- Access requests for invitation-only courses. A learner who is not enrolled
-- sees a "Request Access" button on the catalog card and the course landing
-- page, fills in a short survey (goals, background, domain self-ratings, and the
-- weekly time/meeting commitment), and the reviewers are emailed the answers.
--
-- The toggle is per course and off by default, so turning this on never changes
-- how any existing course behaves. Self-enrollment courses ignore it: there is
-- nothing to request when anyone may enroll.
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS allow_access_request TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_self_enroll;

-- One row per learner per course: the submitted survey plus its review state.
-- Approving a request enrolls the learner, so the enrollment table stays the
-- single source of truth for access.
CREATE TABLE IF NOT EXISTS course_access_requests (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id    BIGINT UNSIGNED NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    status       ENUM('pending','approved','declined') NOT NULL DEFAULT 'pending',
    answers      LONGTEXT NOT NULL,                     -- json: survey key => answer
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at   DATETIME NULL,
    decided_by   BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_car_course_user (course_id, user_id),
    KEY idx_car_course_status (course_id, status, submitted_at),
    CONSTRAINT fk_car_course  FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_car_user    FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE,
    CONSTRAINT fk_car_decider FOREIGN KEY (decided_by) REFERENCES users (id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where the access-request alert goes. Editable in Administration -> Email;
-- blank falls back to the signup alert list, then to every active administrator.
INSERT IGNORE INTO app_config (config_key, config_value)
VALUES ('access_request_notify_email', '');
