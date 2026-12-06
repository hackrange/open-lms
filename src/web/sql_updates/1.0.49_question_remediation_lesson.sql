-- Exam/quiz remediation study-guide links. Each question can point at the course
-- lesson that teaches its topic; when a learner gets the question wrong, the
-- results view shows a "Study" link to that lesson, turning a grade into a study
-- guide. Nullable, so existing questions simply show no link until one is set.
-- No foreign key: a deleted lesson just resolves to "no link" at render time,
-- which is friendlier than blocking the delete or cascading.
ALTER TABLE assessment_questions
  ADD COLUMN IF NOT EXISTS remediation_lesson_id BIGINT UNSIGNED NULL AFTER lesson_id;
