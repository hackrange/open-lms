-- Class instructors. A general instructor works at the course level and sees
-- every learner on the courses they are assigned to. A class instructor works at
-- the group level: their world is one student group, its members, and the
-- courses that group holds. They can message the group, set its meeting, and
-- read its gradebook, engagement report, and course analytics. They see nothing
-- about a learner outside their own group.
--
-- This mirrors the course_instructors model: the permission says "may act as a
-- class instructor", and the assignment table says "on which groups". Holding
-- the permission alone grants access to nothing.

-- Which users instruct which groups.
CREATE TABLE IF NOT EXISTS student_group_instructors (
    group_id    BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    KEY idx_sgi_user (user_id),
    CONSTRAINT fk_sgi_group FOREIGN KEY (group_id)    REFERENCES student_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_sgi_user  FOREIGN KEY (user_id)     REFERENCES users (id)          ON DELETE CASCADE,
    CONSTRAINT fk_sgi_actor FOREIGN KEY (assigned_by) REFERENCES users (id)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The permission and the role that carries it.
INSERT INTO acl_permissions (code, module, description) VALUES
    ('group.instruct', 'courses', 'Act as a class instructor for assigned student groups')
ON DUPLICATE KEY UPDATE description = VALUES(description), module = VALUES(module);

INSERT INTO acl_groups (name, label, description, is_system) VALUES
    ('class_instructors', 'Class Instructor',
     'Messages, schedules, and reports on the student groups they are assigned to.', 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), is_system = 1;

INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g JOIN acl_permissions p ON p.code = 'group.instruct'
WHERE g.name IN ('class_instructors', 'admin');
