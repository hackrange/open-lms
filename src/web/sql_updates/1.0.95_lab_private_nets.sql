-- Private networks a "Full internet" lab may reach (LabPrivateNetService).
--
-- A site that already has lab nodes keeps today's behavior (no limit) until an
-- administrator turns the limit on.  A fresh install starts limited, with an
-- empty list, so a new lab cannot reach any private network by default.
-- INSERT IGNORE keeps whatever an administrator has since chosen.
-- Author: Tim Rice
INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted)
SELECT 'lab_private_restrict', IF((SELECT COUNT(*) FROM lab_nodes) = 0, '1', '0'), 0;

INSERT IGNORE INTO app_config (config_key, config_value, is_encrypted) VALUES
    ('lab_private_cidrs', '', 0);
