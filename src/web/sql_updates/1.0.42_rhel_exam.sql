-- =============================================================================
-- LMS Platform - migration 1.0.42: RHEL performance-exam VM assignments
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run. Backs the
-- student-facing RHEL/RHCSA performance exam, which hands each learner a
-- dedicated pooled Proxmox VM for the duration of the attempt.
--
--   * exam_vm_pool         - the fixed pool of exam VMs (VMIDs 9000-9010). One
--                            row per VM; assignment_id claims it atomically so
--                            two learners can never get the same VM.
--   * exam_vm_assignments  - one row per attempt: which learner, lesson and
--                            exam, the claimed VM, the deadline, and the last
--                            scorecard. Authorization for every broker call
--                            (console/grade/reset) is "this row belongs to the
--                            signed-in user", closing the cross-student BOLA.
--
-- The pool VMIDs must match the broker's PVE_ALLOWED_MIN..MAX range.
-- Existing data is untouched.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS exam_vm_assignments (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    lesson_id      BIGINT UNSIGNED NOT NULL,
    exam_id        VARCHAR(64) NOT NULL,
    vmid           INT UNSIGNED NULL,
    state          ENUM('pending','active','graded','ended','expired') NOT NULL DEFAULT 'pending',
    started_at     DATETIME NULL,
    deadline_at    DATETIME NULL,
    graded_at        DATETIME NULL,
    score_percent    INT NULL,
    passed           TINYINT(1) NULL,
    scorecard_json   MEDIUMTEXT NULL,
    grade_running    TINYINT(1) NOT NULL DEFAULT 0,
    grade_started_at DATETIME NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_examassign_user (user_id),
    KEY idx_examassign_lesson (lesson_id),
    KEY idx_examassign_state (state),
    CONSTRAINT fk_examassign_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exam_vm_pool (
    vmid          INT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NULL,
    held_at       DATETIME NULL,
    PRIMARY KEY (vmid),
    KEY idx_exampool_assignment (assignment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the pool with the broker's VMID range (9000-9010). INSERT IGNORE keeps
-- this idempotent and never disturbs a VM already claimed.
INSERT IGNORE INTO exam_vm_pool (vmid) VALUES
    (9000),(9001),(9002),(9003),(9004),(9005),(9006),(9007),(9008),(9009),(9010);

-- Register the new lesson type so lessons can be created with it. Re-stating the
-- full enum is idempotent.
ALTER TABLE lessons MODIFY COLUMN lesson_type
    ENUM('video','text','pdf','quiz','audio','download','multimedia','survey',
         'presentation','assignment','guacamole','meetup','exam','rhel_exam') NOT NULL;
