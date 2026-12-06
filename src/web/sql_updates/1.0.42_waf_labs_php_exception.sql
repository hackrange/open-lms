-- The lab node form moved from /admin/integrations.php to /admin/labs.php. Its
-- fields legitimately carry node URLs with IP addresses (broker_url,
-- guac_base_url, guac_api_url), which trip OWASP CRS rule 931100 ("RFI: URL
-- Parameter using IP Address") and 403 the save. Seed the same CRS detect-only
-- exception the other admin form pages get, now for /admin/labs.php.
-- INSERT IGNORE so it seeds fresh installs without touching an admin's edits.
INSERT IGNORE INTO waf_whitelist_rules (rule_id, match_type, uri, directive, phase, description, source, is_active)
VALUES (11013, 'beginsWith', '/admin/labs.php', 'ctl:ruleEngine=DetectionOnly', 1,
        'Lab node form posts node URLs and secrets (moved from integrations.php); CRS detect-only here', 'default', 1);
