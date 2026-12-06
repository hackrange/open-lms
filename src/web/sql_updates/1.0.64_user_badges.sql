-- Badges a learner has earned. The catalog itself lives in code
-- (BadgeService::CATALOG), because a badge is a rule as much as a label and a
-- rule belongs with the code that evaluates it. This table only records who
-- earned what, and when.
--
-- awarded_at is the moment the platform noticed, not the moment the milestone
-- happened, since badges are evaluated when a learner is next seen. detail
-- carries the figure that earned it ("10 labs"), so a trophy case can say what
-- the learner actually did rather than repeating the rule.
--
-- A badge is earned once and kept. Nothing here takes one away.
CREATE TABLE IF NOT EXISTS user_badges (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    badge_key  VARCHAR(64) NOT NULL,
    detail     VARCHAR(120) NOT NULL DEFAULT '',
    awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ubg_user_badge (user_id, badge_key),
    KEY idx_ubg_user (user_id),
    CONSTRAINT fk_ubg_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
