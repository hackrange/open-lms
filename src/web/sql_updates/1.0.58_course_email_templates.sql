-- Per-course wording for the two emails a course sends a learner about their
-- place in it: the enrollment note, and the note that an access request was
-- approved. A course with no row here uses the built-in default, so every
-- existing course keeps sending exactly what it sends today.
--
-- is_enabled turns one of those emails off for one course without touching the
-- global notification switch, for a cohort that is told by hand instead.
CREATE TABLE IF NOT EXISTS course_email_templates (
    course_id    BIGINT UNSIGNED NOT NULL,
    template_key VARCHAR(32)  NOT NULL,
    is_enabled   TINYINT(1)   NOT NULL DEFAULT 1,
    subject      VARCHAR(200) NOT NULL,
    heading      VARCHAR(120) NOT NULL,
    body         TEXT         NOT NULL,
    button_label VARCHAR(60)  NOT NULL,
    updated_by   BIGINT UNSIGNED NULL,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (course_id, template_key),
    CONSTRAINT fk_cet_course FOREIGN KEY (course_id)  REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_cet_actor  FOREIGN KEY (updated_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
