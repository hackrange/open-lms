-- Flashcards a learner keeps for themselves, made from course glossary terms.
-- Reading a definition once teaches nobody anything; coming back to it three
-- times over a week does. A card is created when a learner saves a term while
-- reading, and it carries their own notes in their own words.
--
-- The card keeps a snapshot of the term text and points at the glossary entry
-- it came from. If an author later deletes that entry the pointer goes NULL and
-- the learner keeps their card and their notes, rather than losing study work
-- because a course was edited. The definition itself is always read live from
-- the glossary, so a card never shows a stale explanation.
--
-- Notes are plain text. They are stripped of markup on the way in and escaped
-- on the way out, so nothing a learner types can render as HTML anywhere.
CREATE TABLE IF NOT EXISTS user_flashcards (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    course_id   BIGINT UNSIGNED NOT NULL,
    glossary_id BIGINT UNSIGNED NULL,
    term        VARCHAR(120) NOT NULL,
    notes       TEXT NOT NULL,
    reviewed_at DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ufc_owner_term (user_id, course_id, term),
    KEY idx_ufc_user (user_id),
    KEY idx_ufc_glossary (glossary_id),
    CONSTRAINT fk_ufc_user     FOREIGN KEY (user_id)     REFERENCES users (id)           ON DELETE CASCADE,
    CONSTRAINT fk_ufc_course   FOREIGN KEY (course_id)   REFERENCES courses (id)         ON DELETE CASCADE,
    CONSTRAINT fk_ufc_glossary FOREIGN KEY (glossary_id) REFERENCES course_glossary (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
