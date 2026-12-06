-- Explicit display order for courses. Manage Courses and the catalog used to
-- fall back to title or last-updated order, so the course an admin wants seen
-- first drifted to wherever its title or edit time happened to land.
--
-- sort_order is a plain rank: lower shows first. Everything starts at 0, which
-- preserves the old ordering until someone moves a card, because the previous
-- sort key is still the tiebreaker.
ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS sort_order INT NOT NULL DEFAULT 0 AFTER allow_self_enroll;

-- Every listing query is "order by rank, then title", so index that pair.
ALTER TABLE courses
    ADD INDEX IF NOT EXISTS idx_courses_sort (sort_order, title);

-- The dashboard banner used to fall back to a course id hard coded in PHP.
-- The Showcase button now writes this setting, so persist the course that was
-- already on the banner instead of blanking it on upgrade. Installs that never
-- had course 3 simply start with no banner.
INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted)
SELECT 'dashboard_featured_course', '3', 0 FROM DUAL
WHERE EXISTS (SELECT 1 FROM courses WHERE id = 3);
