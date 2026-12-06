<?php
/**
 * Application configuration template.
 *
 * Author: Tim Rice
 *
 * The entrypoint copies this file to /persistent/config/config.php on first boot
 * and fills in generated secrets. Never commit the generated config.php.
 */

return [
    // ------------------------------------------------------------------ database
    'database' => [
        'host'      => '127.0.0.1',
        'port'      => 3306,
        'database'  => 'lms',
        'username'  => 'lms_user',
        'password'  => 'CHANGE_THIS_PASSWORD',
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'socket'    => '/run/mysqld/mysqld.sock',
    ],

    // ---------------------------------------------------------------- encryption
    // Used to encrypt secrets at rest (TOTP seeds, SAML keys, SCIM tokens).
    'encryption' => [
        'key'    => 'CHANGE_THIS_TO_A_RANDOM_32_BYTE_BASE64_STRING',
        'cipher' => 'AES-256-CBC',
        'digest' => 'sha256',
    ],

    // -------------------------------------------------------------------- session
    // Only the cookie name is set here. Timeouts and session id rotation are
    // instance settings (Lockdown -> Sign-in sessions).
    'session' => [
        'name'     => '__Host-lms_session',
    ],

    // ----------------------------------------------------------------------- auth
    'auth' => [
        // Local sign-in and break-glass are normally set in the admin UI
        // (Integrations -> SAML Single Sign-On). Uncomment a key below only as
        // an emergency override; it then wins over the database value:
        //   'local_login_enabled' => true,   // force local login on for everyone
        //   'break_glass_admin'   => 'admin', // account that can always sign in
        'force_saml'          => false,

        'max_login_attempts'  => 5,
        'lockout_duration'    => 1800,   // seconds locked after too many failures

        'password' => [
            'min_length'        => 12,
            'require_uppercase' => true,
            'require_lowercase' => true,
            'require_numbers'   => true,
            'require_special'   => true,
        ],

        'totp' => [
            'enabled'  => true,
            'issuer'   => 'LMS Platform',
            'digits'   => 6,
            'period'   => 30,
            // Rate limiting for the TOTP verification step (per pending login).
            'max_attempts'  => 5,
            'lockout_window' => 900,     // seconds
        ],

        // Self-signup and its email verification. Off by default; course signup
        // links need it on.
        'signup' => [
            'enabled'             => false,
            'require_verification' => true,
            'default_role'        => 'student',
            'token_lifetime'      => 86400,  // 24 hours
        ],
    ],

    // ----------------------------------------------------------------------- scim
    'scim' => [
        // Rate limit failed bearer-token checks (per client IP).
        'max_auth_failures' => 10,
        'lockout_window'    => 900,
    ],

    // ------------------------------------------------------------------- security
    'security' => [
        'csrf_token_name'     => 'csrf_token',
        'csrf_token_lifetime' => 7200,
        'secure_cookies'      => true,
        'hsts'                => 'max-age=31536000; includeSubDomains',
    ],

    // ------------------------------------------------------------------------ mail
    // Used for email verification and notifications.
    'mail' => [
        'enabled'     => false,
        'host'        => 'localhost',
        'port'        => 25,
        'username'    => '',
        'password'    => '',
        'encryption'  => '',            // '', 'tls', or 'ssl'
        'from_address' => 'no-reply@example.com',
        'from_name'   => 'LMS Platform',
    ],

    // ------------------------------------------------------------------------- app
    'app' => [
        'name'     => 'LMS Platform',
        'url'      => 'https://your-domain.com',
        'timezone' => 'UTC',
        'locale'   => 'en_US',
        'debug'    => false,
        'media_path' => '/persistent/images',
        'branding_path' => '/persistent/branding',
        'backup_path' => '/persistent/backups',
        'mail_attachment_path' => '/persistent/mail-attachments',
    ],
];
