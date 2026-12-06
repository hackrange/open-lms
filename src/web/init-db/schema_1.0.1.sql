-- =============================================================================
-- LMS Platform - consolidated schema for fresh installs (version 1.0.1)
-- Author: Tim Rice
--
-- Loaded once on a fresh install by the entrypoint, which replaces
-- the admin password hash placeholder with a generated bcrypt hash. Structure first, then
-- reference and seed data. Forward changes go in sql_updates/ as idempotent
-- migrations.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------- users
CREATE TABLE IF NOT EXISTS users (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username              VARCHAR(150) NOT NULL,
    email                 VARCHAR(255) NOT NULL,
    full_name             VARCHAR(255) NULL,
    first_name            VARCHAR(120) NULL,
    last_name             VARCHAR(120) NULL,
    password_hash         VARCHAR(255) NULL,           -- null for SSO-only users
    auth_source           ENUM('local','saml','scim') NOT NULL DEFAULT 'local',
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    email_verified        TINYINT(1) NOT NULL DEFAULT 0,
    totp_enabled          TINYINT(1) NOT NULL DEFAULT 0,
    totp_secret_encrypted TEXT NULL,
    failed_login_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    account_locked_until  DATETIME NULL,
    preferred_language    VARCHAR(12) NOT NULL DEFAULT 'en',
    last_login_at         DATETIME NULL,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ rbac / acl
CREATE TABLE IF NOT EXISTS acl_groups (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(64) NOT NULL,                  -- machine name, e.g. instructor
    label       VARCHAR(120) NOT NULL,
    description VARCHAR(255) NULL,
    is_system   TINYINT(1) NOT NULL DEFAULT 0,         -- system groups cannot be deleted
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_acl_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS acl_permissions (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(120) NOT NULL,                 -- e.g. course.create
    module      VARCHAR(64) NOT NULL,
    description VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_acl_permissions_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS acl_group_permissions (
    group_id      INT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (group_id, permission_id),
    CONSTRAINT fk_agp_group FOREIGN KEY (group_id) REFERENCES acl_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_agp_perm  FOREIGN KEY (permission_id) REFERENCES acl_permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_acl_groups (
    user_id  BIGINT UNSIGNED NOT NULL,
    group_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, group_id),
    CONSTRAINT fk_uag_user  FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_uag_group FOREIGN KEY (group_id) REFERENCES acl_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------------- sessions
CREATE TABLE IF NOT EXISTS sessions (
    id            VARCHAR(128) NOT NULL,               -- server-side session id
    user_id       BIGINT UNSIGNED NULL,
    ip_address    VARCHAR(45) NULL,
    user_agent    VARCHAR(255) NULL,
    last_activity DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sessions_user (user_id),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------- auth throttling
-- Generic throttle used for the TOTP verification step and SCIM token checks.
-- (Local password login uses the counters on the users table.)
CREATE TABLE IF NOT EXISTS auth_throttle (
    throttle_key     VARCHAR(191) NOT NULL,            -- e.g. totp:42 or scim:203.0.113.9
    attempts         INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until     DATETIME NULL,
    PRIMARY KEY (throttle_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------- user tokens
-- Email verification and password reset tokens (only the hash is stored).
CREATE TABLE IF NOT EXISTS user_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,                      -- sha256 hex
    type       ENUM('email_verify','email_otp','password_reset') NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_tokens_hash (token_hash),
    KEY idx_user_tokens_user (user_id),
    CONSTRAINT fk_user_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------- audit log
CREATE TABLE IF NOT EXISTS audit_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NULL,                  -- null for system / anonymous
    action      VARCHAR(120) NOT NULL,
    entity_type VARCHAR(64) NULL,
    entity_id   BIGINT UNSIGNED NULL,
    ip_address  VARCHAR(45) NULL,
    detail      TEXT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_user (user_id),
    KEY idx_audit_action (action),
    KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ app configuration
-- Key/value store for branding and instance settings. is_encrypted marks values
-- stored ciphertext (decrypted by the app with the config encryption key).
CREATE TABLE IF NOT EXISTS app_config (
    config_key   VARCHAR(120) NOT NULL,
    config_value TEXT NULL,
    is_encrypted TINYINT(1) NOT NULL DEFAULT 0,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (config_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------------- saml / sso
CREATE TABLE IF NOT EXISTS saml_config (
    id                INT UNSIGNED NOT NULL DEFAULT 1,
    is_enabled        TINYINT(1) NOT NULL DEFAULT 0,
    idp_entity_id     VARCHAR(255) NULL,
    idp_sso_url       VARCHAR(500) NULL,
    idp_slo_url       VARCHAR(500) NULL,
    idp_certificate   TEXT NULL,
    sp_entity_id      VARCHAR(255) NULL,
    sp_acs_url        VARCHAR(500) NULL,
    sp_slo_url        VARCHAR(500) NULL,
    group_attribute   VARCHAR(255) NULL,
    attribute_mapping TEXT NULL,                       -- json
    auto_activate     TINYINT(1) NOT NULL DEFAULT 1,
    default_role      VARCHAR(64) NOT NULL DEFAULT 'student',
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saml_group_mappings (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    idp_group    VARCHAR(255) NOT NULL,
    acl_group_id INT UNSIGNED NOT NULL,
    auto_assign  TINYINT(1) NOT NULL DEFAULT 1,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_saml_group_map (idp_group, acl_group_id),
    CONSTRAINT fk_sgm_group FOREIGN KEY (acl_group_id) REFERENCES acl_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------ scim
CREATE TABLE IF NOT EXISTS scim_tokens (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash   CHAR(64) NOT NULL,                    -- sha256 hex of the bearer token
    label        VARCHAR(120) NULL,
    is_revoked   TINYINT(1) NOT NULL DEFAULT 0,
    last_used_at DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_scim_token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- COURSES DOMAIN
-- =========================================================================

-- media assets stored under /persistent/images and served through a handler
CREATE TABLE IF NOT EXISTS media_assets (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    stored_name   VARCHAR(255) NOT NULL,               -- filename on disk (random)
    original_name VARCHAR(255) NOT NULL,
    mime_type     VARCHAR(150) NOT NULL,
    kind          ENUM('video','audio','pdf','image','presentation','file') NOT NULL,
    size_bytes    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256        CHAR(64) NULL,
    uploaded_by   BIGINT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_media_stored_name (stored_name),
    KEY idx_media_uploaded_by (uploaded_by),
    CONSTRAINT fk_media_user FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS courses (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title             VARCHAR(255) NOT NULL,
    slug              VARCHAR(255) NOT NULL,
    summary           VARCHAR(500) NULL,
    description       TEXT NULL,
    cover_media_id    BIGINT UNSIGNED NULL,
    status            ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    visibility        ENUM('restricted','all_users') NOT NULL DEFAULT 'restricted',
    issues_certificate TINYINT(1) NOT NULL DEFAULT 1,
    allow_self_enroll TINYINT(1) NOT NULL DEFAULT 0,
    created_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_courses_slug (slug),
    KEY idx_courses_status (status),
    KEY idx_courses_created_by (created_by),
    CONSTRAINT fk_courses_cover FOREIGN KEY (cover_media_id) REFERENCES media_assets (id) ON DELETE SET NULL,
    CONSTRAINT fk_courses_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Instructors explicitly assigned by an admin to edit/teach a specific course.
CREATE TABLE IF NOT EXISTS course_instructors (
    course_id   BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (course_id, user_id),
    CONSTRAINT fk_ci_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_ci_user   FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_chapters (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id  BIGINT UNSIGNED NOT NULL,
    title      VARCHAR(255) NOT NULL,
    position   INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_chapters_course (course_id, position),
    CONSTRAINT fk_chapters_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lessons (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    chapter_id  BIGINT UNSIGNED NOT NULL,
    course_id   BIGINT UNSIGNED NOT NULL,              -- denormalized for access checks
    title       VARCHAR(255) NOT NULL,
    lesson_type ENUM('video','text','pdf','quiz','audio','download','multimedia',
                     'survey','presentation','assignment','guacamole','meetup','exam') NOT NULL,
    content     LONGTEXT NULL,                         -- json payload specific to the type
    position    INT UNSIGNED NOT NULL DEFAULT 0,
    status      ENUM('draft','published') NOT NULL DEFAULT 'draft',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_lessons_chapter (chapter_id, position),
    KEY idx_lessons_course (course_id),
    CONSTRAINT fk_lessons_chapter FOREIGN KEY (chapter_id) REFERENCES course_chapters (id) ON DELETE CASCADE,
    CONSTRAINT fk_lessons_course  FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Media referenced by a lesson (multimedia lessons may reference several).
CREATE TABLE IF NOT EXISTS lesson_assets (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    lesson_id      BIGINT UNSIGNED NOT NULL,
    media_asset_id BIGINT UNSIGNED NOT NULL,
    position       INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_lesson_assets_lesson (lesson_id, position),
    CONSTRAINT fk_la_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE,
    CONSTRAINT fk_la_media  FOREIGN KEY (media_asset_id) REFERENCES media_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enrollments (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    status      ENUM('active','completed','dropped') NOT NULL DEFAULT 'active',
    enrolled_by BIGINT UNSIGNED NULL,                  -- null = self-enrolled
    enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_enrollment (course_id, user_id),
    KEY idx_enrollments_user (user_id),
    CONSTRAINT fk_enroll_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_enroll_user   FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lesson_progress (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    lesson_id    BIGINT UNSIGNED NOT NULL,
    course_id    BIGINT UNSIGNED NOT NULL,
    status       ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
    completed_at DATETIME NULL,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_progress (user_id, lesson_id),
    KEY idx_progress_course (user_id, course_id),
    CONSTRAINT fk_progress_user   FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_progress_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE,
    CONSTRAINT fk_progress_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Reference and seed data
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

-- ------------------------------------------------------------- system roles
INSERT INTO acl_groups (name, label, description, is_system) VALUES
    ('admin',      'Administrator', 'Full control of the platform.',              1),
    ('instructor', 'Instructor',    'Teaches and manages assigned courses.',      1),
    ('student',    'Student',       'Enrolls in and takes courses.',              1)
ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), is_system = 1;

-- -------------------------------------------------------------- permissions
INSERT INTO acl_permissions (code, module, description) VALUES
    ('course.create',     'courses', 'Create new courses'),
    ('course.edit',       'courses', 'Edit courses'),
    ('course.delete',     'courses', 'Delete courses'),
    ('course.publish',    'courses', 'Publish or unpublish courses'),
    ('chapter.manage',    'courses', 'Manage chapters'),
    ('lesson.manage',     'courses', 'Manage lessons'),
    ('enrollment.manage', 'courses', 'Assign and remove student enrollments'),
    ('media.manage',      'media',   'Upload and manage media assets'),
    ('report.view',       'reports', 'View course and progress reports'),
    ('user.manage',       'admin',   'Create and manage user accounts'),
    ('role.manage',       'admin',   'Manage roles and permissions'),
    ('branding.manage',   'admin',   'Manage branding and theming'),
    ('saml.manage',       'admin',   'Configure SAML single sign-on'),
    ('scim.manage',       'admin',   'Manage SCIM provisioning tokens'),
    ('email.manage',      'admin',   'Configure the email integration'),
    ('audit.view',        'admin',   'View the audit log')
ON DUPLICATE KEY UPDATE description = VALUES(description), module = VALUES(module);

-- admin gets every permission
INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g CROSS JOIN acl_permissions p WHERE g.name = 'admin';

-- instructor teaches the courses they are assigned to: no creating and no
-- publishing. Creating belongs to the Course Author role (migration 1.0.93),
-- and publishing to an administrator, unless an admin grants it on Roles.
INSERT IGNORE INTO acl_group_permissions (group_id, permission_id)
SELECT g.id, p.id FROM acl_groups g JOIN acl_permissions p
    ON p.code IN ('course.edit','chapter.manage',
                  'lesson.manage','enrollment.manage','media.manage','report.view')
WHERE g.name = 'instructor';

-- student gets no management permissions (access is by enrollment only)

-- --------------------------------------------------------------- saml config
INSERT INTO saml_config (id, is_enabled, default_role, auto_activate, attribute_mapping)
VALUES (1, 0, 'student', 1,
    '{"email":"email","username":"username","full_name":"displayName","first_name":"firstName","last_name":"lastName"}')
ON DUPLICATE KEY UPDATE id = 1;

-- --------------------------------------------- branding defaults (OpenLMS palette)
INSERT INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('app_name',          'LMS Platform', 0),
    ('brand_color',       '#D71105', 0),
    ('brand_hover_color', '#5E0C09', 0),
    ('header_color',      '#0E0E0E', 0),
    ('footer_color',      '#0E0E0E', 0),
    ('body_bg_color',     '#FFFFFF', 0),
    ('box_color',         '#F5F5F5', 0),
    ('muted_color',       '#686868', 0),
    ('success_color',     '#0D9700', 0),
    ('text_color',        '#0E0E0E', 0),
    ('border_radius',     '10px', 0),
    ('nav_width',         '260', 0),
    ('logo_url',          '', 0),
    ('footer_logo_url',   '', 0),
    ('default_language',  'en', 0),
    ('local_login_enabled', '1', 0)
ON DUPLICATE KEY UPDATE config_value = config_value;   -- keep admin edits on re-run

-- ---------------------------------------------------------------- admin user
INSERT INTO users (username, email, full_name, password_hash, auth_source, is_active, email_verified)
VALUES ('admin', 'admin@example.com', 'Administrator', 'CHANGEME_ADMIN_HASH', 'local', 1, 1)
ON DUPLICATE KEY UPDATE username = username;

INSERT IGNORE INTO user_acl_groups (user_id, group_id)
SELECT u.id, g.id FROM users u JOIN acl_groups g ON g.name = 'admin' WHERE u.username = 'admin';
