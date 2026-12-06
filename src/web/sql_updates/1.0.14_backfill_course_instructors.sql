-- =============================================================================
-- LMS Platform - migration 1.0.14: backfill course creators as instructors
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. canManage() now grants
-- non-admins course management ONLY through an explicit course_instructors
-- assignment (the course.edit permission alone no longer implies access, and the
-- old "creator" bypass is gone). To preserve existing access, every course's
-- creator is recorded as an instructor of that course. INSERT IGNORE skips rows
-- that already exist, so re-running is a no-op.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO course_instructors (course_id, user_id, assigned_by)
SELECT c.id, c.created_by, c.created_by
FROM courses c
WHERE c.created_by IS NOT NULL;
