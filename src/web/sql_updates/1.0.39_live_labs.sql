-- Live Labs: disposable per-student lab containers brokered through Guacamole.
-- Author: Tim Rice
--
-- lab_nodes is the pool of lab servers (each Local or Remote).  The LMS schedules
-- disposable labs onto a node and tears them down through its broker.

CREATE TABLE IF NOT EXISTS lab_nodes (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name              VARCHAR(120) NOT NULL,
    mode              ENUM('local','remote') NOT NULL DEFAULT 'local',
    broker_url        VARCHAR(255) NOT NULL,               -- e.g. http://broker:9000
    broker_secret_enc TEXT NULL,                           -- shared secret (encrypted)
    broker_user       VARCHAR(255) NULL,                   -- optional remote basic-auth
    broker_pass_enc   TEXT NULL,
    broker_totp_enc   TEXT NULL,                           -- optional remote TOTP seed
    guac_base_url     VARCHAR(255) NOT NULL,               -- node's guacamole (proxy backend + auth-json exchange)
    json_secret_enc   TEXT NULL,                           -- node guacamole JSON_SECRET_KEY (encrypted)
    capacity          INT UNSIGNED NOT NULL DEFAULT 10,
    enabled           TINYINT(1) NOT NULL DEFAULT 1,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lab_nodes_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Track the provisioned container and node on each ticket, plus a heartbeat for
-- idle teardown.
ALTER TABLE guac_lab_tickets ADD COLUMN IF NOT EXISTS lab_id       VARCHAR(128) NULL;
ALTER TABLE guac_lab_tickets ADD COLUMN IF NOT EXISTS node_id      INT UNSIGNED NULL;
ALTER TABLE guac_lab_tickets ADD COLUMN IF NOT EXISTS last_seen_at DATETIME NULL;
