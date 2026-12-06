-- Multi-Proxmox support: a table of Proxmox lab servers (parallel to lab_nodes
-- for the container brokers) so more Proxmox hosts can be added as the lab scales,
-- with all configuration managed in the admin GUI instead of env/JSON files.
--
-- Two config layers live here:
--   * LMS -> broker:   broker_url + broker_token_enc (X-Broker-Token)
--   * broker -> Proxmox: pve_host, pve_node, pve_token_enc, pool, template_vmid,
--                        snapshot, verify_ssl  (surfaced in the GUI; the broker
--                        may later fetch these instead of reading its own env)
CREATE TABLE IF NOT EXISTS pve_nodes (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(120) NOT NULL,
    broker_url    VARCHAR(255) NOT NULL,
    broker_token_enc TEXT,
    pve_host      VARCHAR(255) DEFAULT NULL,
    pve_node      VARCHAR(120) DEFAULT NULL,
    pve_token_enc TEXT,
    pool          VARCHAR(120) DEFAULT NULL,
    template_vmid INT DEFAULT NULL,
    snapshot      VARCHAR(120) NOT NULL DEFAULT 'clean-baseline',
    -- Low-privilege PVE-realm login the broker uses for noVNC vncproxy tickets
    -- (Proxmox rejects API tokens for vncwebsocket); kept here so it too is
    -- GUI-managed rather than living in the broker env.
    console_user     VARCHAR(120) DEFAULT NULL,
    console_pass_enc TEXT,
    verify_ssl    TINYINT(1) NOT NULL DEFAULT 0,
    enabled       TINYINT(1) NOT NULL DEFAULT 1,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Each pooled exam/practice VM belongs to exactly one Proxmox server.  Existing
-- rows default to node 1 (the migrated original broker).
ALTER TABLE exam_vm_pool
    ADD COLUMN IF NOT EXISTS pve_node_id INT NOT NULL DEFAULT 1 AFTER vmid;
