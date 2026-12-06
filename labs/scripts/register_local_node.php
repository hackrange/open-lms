<?php
// Register (or update) the local lab node from env secrets.
// Author: Tim Rice
declare(strict_types=1);
require '/tmp/cli_boot.php';

use Lms\LabNodeService;
use Lms\BrokerClient;

$id = LabNodeService::save([
    'name'          => 'local',
    'mode'          => 'local',
    'broker_url'    => 'http://broker:9000',
    'broker_secret' => getenv('BROKER_SECRET'),
    'guac_base_url' => 'https://guac-tls',        // TLS front for the /lab proxy
    'guac_api_url'  => 'http://guacamole:8080',    // internal HTTP for the token API
    'json_secret'   => getenv('JSON_SECRET_KEY'),
    'capacity'      => 10,
    'enabled'       => 1,
]);
echo "local node id={$id}\n";
echo 'broker health: ' . json_encode(BrokerClient::health(LabNodeService::getNode($id))) . "\n";
