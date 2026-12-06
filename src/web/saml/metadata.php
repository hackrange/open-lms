<?php
/**
 * SP metadata endpoint (public). Identity providers consume this XML.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\SamlService;

try {
    $xml = SamlService::metadataXml();
} catch (\Throwable $e) {
    http_response_code(500);
    exit('Metadata is not available. Configure SAML first.');
}

header('Content-Type: application/samlmetadata+xml');
header('Content-Disposition: attachment; filename="lms-sp-metadata.xml"');
echo $xml;
