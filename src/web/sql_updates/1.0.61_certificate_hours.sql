-- Credit hours printed on a course completion certificate. A course that runs
-- 80 hours and one that runs 2 both handed out the same certificate, so there
-- was no way for a learner to show an employer how much study the course took.
--
-- NULL means "no hours recorded", which is what every existing course gets, so
-- their certificates keep printing exactly as they do today. The instructor
-- fills the field in Course details and the line appears on the PDF. Half hours
-- are common in a lesson plan, hence one decimal place.
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS certificate_hours DECIMAL(6,1) UNSIGNED NULL AFTER issues_certificate;
