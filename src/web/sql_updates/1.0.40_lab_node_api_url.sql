-- Split a lab node's Guacamole endpoints: guac_api_url is the internal HTTP
-- endpoint the LMS uses for the token API (no TLS needed on the private network),
-- while guac_base_url stays the TLS front that the /lab reverse proxy connects to.
-- Author: Tim Rice
ALTER TABLE lab_nodes ADD COLUMN IF NOT EXISTS guac_api_url VARCHAR(255) NULL AFTER guac_base_url;
