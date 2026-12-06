-- Add a 'caption' media kind so a WebVTT subtitle track can live in the media
-- library alongside the video it belongs to. Caption assets are served through
-- the same access-controlled /media.php handler as the video, and they are
-- deliberately excluded from a lesson's Downloads strip (which lists only the
-- 'pdf' and 'file' kinds) so a subtitle file never shows up as a handout.
ALTER TABLE media_assets
    MODIFY kind ENUM('video','audio','pdf','image','presentation','file','link','caption') NOT NULL;
