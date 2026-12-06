-- Per-user, per-course drip exemption. An admin can turn off drip release for a
-- specific learner on a specific course, so that learner sees every chapter
-- immediately regardless of the drip_days schedule. Useful for a late joiner who
-- needs to catch up, a reviewer, or anyone who should not wait out the weekly
-- release. Drip stays in force for everyone else on the course.
--
-- Stored on the enrollment because that IS the per-user-per-course record.
-- Default 0 preserves existing behavior for every current enrollment.
ALTER TABLE enrollments
  ADD COLUMN drip_exempt TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
