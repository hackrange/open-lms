-- Add a 'link' media kind and an external_url column so the media library can
-- hold hyperlinks to external documents or videos. Link assets are served
-- through the same access-controlled /media.php handler, which redirects an
-- authenticated, authorized user to the target URL.
ALTER TABLE media_assets
    MODIFY kind ENUM('video','audio','pdf','image','presentation','file','link') NOT NULL;

ALTER TABLE media_assets
    ADD COLUMN IF NOT EXISTS external_url VARCHAR(2048) NULL AFTER sha256;
