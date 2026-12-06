-- =============================================================================
-- LMS Platform - migration 1.0.79: HLS copies of captioned lesson videos
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- An Apple TV shows captions only when they are listed in an HLS playlist, so
-- every video lesson with a caption track gets an HLS copy of its video for
-- AirPlay. The copy is a rewrap of the same streams, not a re-encode, and lives
-- under /persistent/hls/<media id>/. One row per video records the source file
-- it was made from (size and modified time), so a replaced video is rewrapped
-- again, and how the last attempt went, so a file ffmpeg cannot read is tried a
-- few times and then left alone instead of every two minutes forever.
--
-- The row goes with its media asset. The directory is swept by the worker.
-- =============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS media_hls (
    media_id        BIGINT UNSIGNED  NOT NULL,
    src_size        BIGINT UNSIGNED  NOT NULL,
    src_mtime       BIGINT UNSIGNED  NOT NULL,
    status          ENUM('ready', 'failed') NOT NULL,
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    duration        DECIMAL(10, 3)   NULL,
    target_duration SMALLINT UNSIGNED NULL,
    stream_inf      VARCHAR(500)     NULL,
    error           VARCHAR(500)     NULL,
    updated_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (media_id),
    CONSTRAINT fk_media_hls_asset FOREIGN KEY (media_id)
        REFERENCES media_assets (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
