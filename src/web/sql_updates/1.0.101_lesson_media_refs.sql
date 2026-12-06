-- =============================================================================
-- 1.0.101  Index of media a lesson's text references
-- Author: Tim Rice
--
-- Idempotent.  One row per media file a lesson's content points at through
-- /media.php, so the media access check can find those lessons without reading
-- every lesson.  The rows are refreshed when a lesson is opened; the access
-- check still confirms the reference in the lesson itself.
-- =============================================================================
CREATE TABLE IF NOT EXISTS lesson_media_refs (
    lesson_id      BIGINT UNSIGNED NOT NULL,
    media_asset_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (lesson_id, media_asset_id),
    KEY idx_lesson_media_refs_media (media_asset_id),
    CONSTRAINT fk_lesson_media_refs_lesson FOREIGN KEY (lesson_id) REFERENCES lessons (id) ON DELETE CASCADE,
    CONSTRAINT fk_lesson_media_refs_media FOREIGN KEY (media_asset_id) REFERENCES media_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
