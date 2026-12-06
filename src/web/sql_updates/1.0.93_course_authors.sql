-- =============================================================================
-- LMS Platform - migration 1.0.93: the Course Author role
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- An instructor who may also create courses. A new course belongs to the person
-- who made it (they are assigned to it at creation). An instructor can change
-- only courses they created or were assigned to, and nobody in this role can
-- publish: a course stays a draft until an administrator makes it live.
--
-- Permissions already granted to other roles are left alone, so a site that
-- deliberately gave its instructors more keeps what it chose.
-- =============================================================================
SET NAMES utf8mb4;

INSERT INTO acl_groups (name, label, description, is_system) VALUES
    ('course_authors', 'Instructor (course author)',
     'An instructor who can also create courses. New courses stay in draft until an administrator publishes them.', 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), is_system = 1;

INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g JOIN acl_permissions p
    ON p.code IN ('course.create','course.edit','chapter.manage','lesson.manage',
                  'enrollment.manage','media.manage','report.view')
WHERE g.name = 'course_authors';
