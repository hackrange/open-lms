-- Manual chapter holds for a cohort. The mirror image of group_chapter_unlocks:
-- a row here forces one chapter shut for every member of the group even though
-- the drip schedule has already opened it, so an instructor can hold back the
-- final exam week, or close a chapter that is being rewritten, without dragging
-- the whole class backwards.
--
-- A hold beats a manual unlock and beats the schedule. The per-learner
-- drip_exempt switch still opens everything for that one learner.
CREATE TABLE IF NOT EXISTS group_chapter_locks (
    group_id   BIGINT UNSIGNED NOT NULL,
    chapter_id BIGINT UNSIGNED NOT NULL,
    locked_by  BIGINT UNSIGNED NULL,
    locked_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, chapter_id),
    KEY idx_gcl_chapter (chapter_id),
    CONSTRAINT fk_gcl_group   FOREIGN KEY (group_id)   REFERENCES student_groups (id)  ON DELETE CASCADE,
    CONSTRAINT fk_gcl_chapter FOREIGN KEY (chapter_id) REFERENCES course_chapters (id) ON DELETE CASCADE,
    CONSTRAINT fk_gcl_actor   FOREIGN KEY (locked_by)  REFERENCES users (id)           ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
