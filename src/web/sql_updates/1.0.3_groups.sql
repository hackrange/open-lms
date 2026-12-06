-- =============================================================================
-- LMS Platform - migration 1.2.0: student groups (cohorts)
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Adds cohort grouping
-- so students can be grouped and whole groups assigned to courses, alongside the
-- existing per-user enrollments. Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS student_groups (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(160) NOT NULL,
    description VARCHAR(500) NULL,
    created_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sg_name (name),
    CONSTRAINT fk_sg_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_group_members (
    group_id BIGINT UNSIGNED NOT NULL,
    user_id  BIGINT UNSIGNED NOT NULL,
    added_by BIGINT UNSIGNED NULL,
    added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (group_id, user_id),
    KEY idx_sgmem_user (user_id),
    CONSTRAINT fk_sgmem_group FOREIGN KEY (group_id) REFERENCES student_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_sgmem_user  FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_sgmem_addedby FOREIGN KEY (added_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_group_assignments (
    course_id   BIGINT UNSIGNED NOT NULL,
    group_id    BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (course_id, group_id),
    KEY idx_cga_group (group_id),
    CONSTRAINT fk_cga_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_cga_group  FOREIGN KEY (group_id) REFERENCES student_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_cga_assignedby FOREIGN KEY (assigned_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
