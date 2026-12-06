-- =============================================================================
-- LMS Platform - migration 1.0.80: shareable signup / enrollment links
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- A course can carry one public link for flyers, emails and social posts. A
-- visitor without an account creates one on the same page, and someone who
-- already has an account signs in and enrolls. The link is its own door: it
-- admits people whether or not the catalog offers self-enrollment, because the
-- author who shared it has already decided to let them in.
--
-- signup_link_token is the secret in the URL, separate from public_id so a link
-- that leaked onto the wrong forum can be replaced without breaking every
-- bookmark learners already have. NULL means no link was ever made, and the
-- enabled flag lets an author pause a campaign without losing the address.
-- The two counters are the numbers an author asks about first: how many people
-- came in through the link, and how many of them were new to the site.
--
-- course_signup_intents bridges the gap between "create account" and "email
-- verified": the account cannot sign in until it confirms its address, so the
-- course it came for is remembered here and settled at verification, from
-- whichever browser the code is typed into.
-- =============================================================================
SET NAMES utf8mb4;

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS signup_link_token CHAR(32) NULL AFTER enrollment_closed_message,
    ADD COLUMN IF NOT EXISTS signup_link_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER signup_link_token,
    ADD COLUMN IF NOT EXISTS signup_link_signups INT UNSIGNED NOT NULL DEFAULT 0 AFTER signup_link_enabled,
    ADD COLUMN IF NOT EXISTS signup_link_enrollments INT UNSIGNED NOT NULL DEFAULT 0 AFTER signup_link_signups,
    ADD UNIQUE INDEX IF NOT EXISTS uq_courses_signup_link (signup_link_token);

CREATE TABLE IF NOT EXISTS course_signup_intents (
    user_id    BIGINT UNSIGNED NOT NULL,
    course_id  BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    KEY idx_csint_course (course_id),
    CONSTRAINT fk_csint_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE,
    CONSTRAINT fk_csint_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
