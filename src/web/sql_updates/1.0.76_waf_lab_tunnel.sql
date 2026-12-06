-- =============================================================================
-- LMS Platform - migration 1.0.76: let the Guacamole HTTP tunnel through
-- Author: Tim Rice
--
-- Idempotent: applied on every boot by md5, safe to re-run.
--
-- A lab session normally rides a WebSocket, and a WebSocket carries no request
-- body for the CRS to score, so the rules never had an opinion about it. When
-- the WebSocket cannot be established -- a proxy in front that does not forward
-- the upgrade, or a corporate egress that strips it -- guacamole-common-js
-- falls back to its HTTP tunnel and posts the same session as a stream of
-- application/octet-stream requests instead.
--
-- CRS 920420 does not allow that content type, which scores 5 and trips the
-- anomaly threshold, so POST /lab/<ticket>/tunnel?write:<uuid> is refused with
-- a 403 while GET ...?read:<uuid> is untouched. The lab paints its first frame
-- and then ignores the keyboard and mouse forever, which reads as a hung desktop
-- rather than as a blocked request, and nothing in the lesson says otherwise.
--
-- The body being refused is the Guacamole wire protocol: opaque binary frames
-- the CRS cannot parse into anything meaningful, on a path already gated by a
-- 128-bit ticket that fails closed to a dead address when it is unknown. There
-- is no injection surface here to give up, so exclude the path rather than
-- widen tx.allowed_request_content_type for the whole site.
--
-- requestBodyAccess=Off is the other half and matters on its own: SecRequestBody
-- Limit is enforced by the body processor, not by a rule, so DetectionOnly does
-- not exempt it. A large paste or a file transfer through the tunnel would be
-- rejected with a 500 before the application ever saw it, and buffering every
-- keystroke frame costs latency on the one path where latency is the product.
-- =============================================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES
  (11027, 'beginsWith', '/lab/', 'ctl:ruleEngine=DetectionOnly', 1,
   'Guacamole HTTP tunnel fallback posts application/octet-stream', 'default', 1),
  (11028, 'beginsWith', '/lab/', 'ctl:requestBodyAccess=Off', 1,
   'Do not buffer the binary lab tunnel stream', 'default', 1);
