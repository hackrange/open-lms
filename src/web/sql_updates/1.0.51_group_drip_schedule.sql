-- Cohort drip scheduling. A student group that holds a course can carry its own
-- drip start date, and every member of that group runs on it instead of their
-- own enrollment date. That is what makes a cohort a cohort: someone who joins
-- in week six sees week six, the same as everyone else in the class.
--
-- Moving the start date earlier fast-forwards the group (more chapters open);
-- moving it later holds the group back. NULL keeps today's behavior, where each
-- learner's clock starts when they personally gained access.
ALTER TABLE course_group_assignments
    ADD COLUMN IF NOT EXISTS drip_start_at DATETIME NULL AFTER assigned_at;

-- Per-learner exception, for the one student who needs a different schedule from
-- their cohort. Set, it beats the group's date; NULL falls through to the group,
-- then to the learner's own access date. drip_exempt stays the full-open switch.
ALTER TABLE enrollments
    ADD COLUMN IF NOT EXISTS drip_start_at DATETIME NULL AFTER drip_exempt;

-- Manual chapter unlocks for a cohort. A row here forces one chapter open for
-- every member of the group no matter where the schedule has reached, so an
-- instructor can hand out a single week early (a make-up week, a lab everyone
-- needs before Thursday) without moving the whole class forward.
CREATE TABLE IF NOT EXISTS group_chapter_unlocks (
    group_id    BIGINT UNSIGNED NOT NULL,
    chapter_id  BIGINT UNSIGNED NOT NULL,
    unlocked_by BIGINT UNSIGNED NULL,
    unlocked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, chapter_id),
    KEY idx_gcu_chapter (chapter_id),
    CONSTRAINT fk_gcu_group   FOREIGN KEY (group_id)    REFERENCES student_groups (id)  ON DELETE CASCADE,
    CONSTRAINT fk_gcu_chapter FOREIGN KEY (chapter_id)  REFERENCES course_chapters (id) ON DELETE CASCADE,
    CONSTRAINT fk_gcu_actor   FOREIGN KEY (unlocked_by) REFERENCES users (id)           ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
