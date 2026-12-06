<?php
/**
 * Standalone guacamole-auth-json token signer for testing the dynamic lab
 * connection path. Same crypto as the LMS GuacamoleService.
 *
 * Env: JSON_KEY (32 hex), HOSTP (hostname), PORT, USER, PASS, PROTO.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

$secretHex = (string) getenv('JSON_KEY');
$key = hex2bin($secretHex);
if ($key === false || strlen($key) !== 16) {
    fwrite(STDERR, "JSON_KEY must be 32 hex chars\n");
    exit(1);
}

$payload = [
    'username'    => 'student',
    'expires'     => (string) ((time() + 3600) * 1000),   // ms since epoch
    'connections' => [
        'Lab' => [
            'protocol'   => getenv('PROTO') ?: 'ssh',
            'parameters' => [
                'hostname' => getenv('HOSTP') ?: 'labtest',
                'port'     => getenv('PORT') ?: '22',
                'username' => getenv('USER') ?: 'student',
                'password' => getenv('PASS') ?: '',
            ],
        ],
    ],
];

$json   = json_encode($payload, JSON_UNESCAPED_SLASHES);
$sig    = hash_hmac('sha256', $json, $key, true);
$signed = $sig . $json;
$enc    = openssl_encrypt($signed, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, str_repeat("\0", 16));
echo base64_encode($enc);
