-- Practice ("Try It Now") VM labs reuse the exam VM pool and the assignment
-- table so the pool has a single, race-safe allocator shared with graded exams.
-- A mode column tells the two apart: 'exam' is graded, 'practice' is a free
-- ungraded lab session on an ordinary lesson (no exam_id, no scorecard).
ALTER TABLE exam_vm_assignments
    ADD COLUMN IF NOT EXISTS mode ENUM('exam','practice') NOT NULL DEFAULT 'exam' AFTER exam_id;
