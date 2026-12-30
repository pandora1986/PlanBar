<?php
// Vorlage für config.php (neben src/, nicht im Webroot, nicht im Repo). Bedeutung der Werte: README.md, Abschnitt „Konfiguration“.
return [
    'base_url' => 'https://termine.example.de',

    'timezone' => 'Europe/Berlin',

    'block_other_event_types' => true,

    'admin' => [
        'user' => 'admin',
        'password_hash' => '',
    ],

    'secret_key' => '',

    'caldav' => [
        'user' => '',
        'password' => '',
    ],

    'mail' => [
        'test_mode' => true,
        'sender' => 'termine@example.de',
        'sender_name' => 'PlanBar',
        'smtp_host' => '',
        'smtp_port' => 587,
        'smtp_security' => 'tls',
        'smtp_user' => '',
        'smtp_password' => '',
    ],

    'embed_allowed' => [],

    'presets' => [
        'company' => '',
        'logo_url' => '',
        'color' => '',
        'contact_note' => '',
        'footer' => '',
        'imprint_url' => '',
        'privacy_url' => '',
    ],
];
