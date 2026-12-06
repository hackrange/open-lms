-- Per-course glossary. A course aimed at career changers is full of words that
-- a technical author stops noticing: subnet, SIEM, control, attestation. The
-- lesson text cannot stop and define every one of them without turning into a
-- dictionary, so the definitions live here instead, and the lesson renderer
-- turns the first mention of a term into a link that opens its definition.
--
-- Scoped to one course on purpose. The same word means different things in
-- different subjects, and an author should be able to write the definition that
-- fits the course they are teaching.
--
-- aliases holds other spellings that should match the same entry, comma
-- separated ("SIEM, security information and event management"). term is unique
-- per course so an author cannot end up with two competing definitions.
CREATE TABLE IF NOT EXISTS course_glossary (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id  BIGINT UNSIGNED NOT NULL,
    term       VARCHAR(120) NOT NULL,
    aliases    VARCHAR(255) NOT NULL DEFAULT '',
    definition TEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cgl_course_term (course_id, term),
    KEY idx_cgl_course (course_id),
    CONSTRAINT fk_cgl_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
    CONSTRAINT fk_cgl_author FOREIGN KEY (created_by) REFERENCES users (id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
