-- Pin the TLS certificate the LMS accepts from each lab node and Proxmox
-- broker.  Holds the SHA-256 fingerprint (64 hex digits) the node installer
-- prints; NULL means no pin, so an https:// URL gets the normal certificate
-- authority check.
-- Author: Tim Rice
ALTER TABLE lab_nodes ADD COLUMN IF NOT EXISTS tls_fingerprint CHAR(64) NULL AFTER guac_api_url;
ALTER TABLE pve_nodes ADD COLUMN IF NOT EXISTS tls_fingerprint CHAR(64) NULL AFTER broker_token_enc;
