-- Per-student lab identity: the private Kubernetes cluster, lab Git account and
-- lab package registry token a course issues to each learner.  The credentials
-- themselves are created on the lab services host; this table remembers which
-- learner owns which set so a lab launch does not have to create them again.
-- Author: Tim Rice

CREATE TABLE IF NOT EXISTS lab_identities (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    slug       VARCHAR(64)     NOT NULL,
    payload    LONGTEXT        NOT NULL,
    created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME        NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lab_identity_user (user_id),
    UNIQUE KEY uq_lab_identity_slug (slug),
    CONSTRAINT fk_lab_identity_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
