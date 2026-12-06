-- Track the automatically built printable PDF for a lesson.
--
-- One row per lesson that has (or should have) a branded PDF attached. The
-- content hash covers everything the PDF renders from, so the worker can tell a
-- lesson whose text changed from one that only moved, and rebuild just the
-- first. media_asset_id points at the asset it keeps refreshing in place, so a
-- rebuild never leaves duplicate downloads behind.
CREATE TABLE IF NOT EXISTS lesson_pdfs (
    lesson_id      BIGINT UNSIGNED NOT NULL,
    media_asset_id BIGINT UNSIGNED NULL,
    content_hash   CHAR(64) NOT NULL,
    status         ENUM('ok','error') NOT NULL DEFAULT 'ok',
    attempts       INT UNSIGNED NOT NULL DEFAULT 0,
    last_error     VARCHAR(500) NULL,
    built_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (lesson_id),
    KEY idx_lesson_pdfs_media (media_asset_id),
    CONSTRAINT fk_lesson_pdfs_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE,
    CONSTRAINT fk_lesson_pdfs_media FOREIGN KEY (media_asset_id) REFERENCES media_assets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
