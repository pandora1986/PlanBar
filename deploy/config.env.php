<?php
declare(strict_types=1);

// config.php im Docker-Image: liest alle Einstellungen aus Umgebungsvariablen.
// Die Variablen kommen per env_file aus .env (Vorlage: deploy/env.example).
// Webhosting und Staging verwenden weiterhin eine normale config.php (Vorlage: config.example.php).

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    return $value === false ? $default : trim($value);
};
$isTrue = static fn (string $value): bool => !in_array(strtolower($value), ['0', 'false', 'no', 'off', ''], true);

$trustedHosts = array_values(array_filter(preg_split('/[\s,]+/', $env('PB_TRUSTED_HOSTS')) ?: []));

return [
    // Ohne Angabe gilt die Vorgabe aus src/bootstrap.php
    ...($trustedHosts ? ['trusted_hosts' => $trustedHosts] : []),
    'base_url' => rtrim($env('PB_BASE_URL'), '/'),
    'timezone' => $env('PB_TIMEZONE', 'Europe/Berlin'),
    'block_other_event_types' => $isTrue($env('PB_BLOCK_OTHER_EVENT_TYPES', 'true')),
    'admin' => [
        'user' => $env('PB_ADMIN_USER', 'admin'),
        'password_hash' => $env('PB_ADMIN_PASSWORD_HASH'),
    ],
    'secret_key' => $env('PB_SECRET_KEY'),
    'caldav' => [
        'user' => $env('PB_CALDAV_USER'),
        'password' => $env('PB_CALDAV_PASSWORD'),
    ],
    'mail' => [
        'test_mode' => $isTrue($env('PB_MAIL_TEST_MODE', 'true')),
        'sender' => $env('PB_MAIL_SENDER', 'termine@example.invalid'),
        'sender_name' => $env('PB_MAIL_SENDER_NAME', 'PlanBar'),
        'smtp_host' => $env('PB_SMTP_HOST'),
        'smtp_port' => (int) $env('PB_SMTP_PORT', '587'),
        'smtp_security' => $env('PB_SMTP_SECURITY', 'tls'),
        'smtp_user' => $env('PB_SMTP_USER'),
        'smtp_password' => $env('PB_SMTP_PASSWORD'),
    ],
    // Mehrere Adressen durch Komma oder Leerzeichen trennen
    'embed_allowed' => array_values(array_filter(preg_split('/[\s,]+/', $env('PB_EMBED_ALLOWED')) ?: [])),
    // Online-Zahlung und Rechnung. Normalerweise leer: Die Schlüssel werden in der Nutzerverwaltung hinterlegt.
    // Hier gesetzt haben sie Vorrang und sind in der Oberfläche gesperrt.
    'payments' => [
        'stripe_key' => $env('PB_STRIPE_SECRET_KEY'),
        'stripe_webhook_secret' => $env('PB_STRIPE_WEBHOOK_SECRET'),
        'sevdesk_token' => $env('PB_SEVDESK_TOKEN'),
    ],
    // Vorgaben für die Einstellungen der Nutzerverwaltung. Was dort gespeichert wird, hat Vorrang.
    'presets' => [
        'company' => $env('PB_COMPANY'),
        'logo_url' => $env('PB_LOGO_URL'),
        'color' => $env('PB_COLOR'),
        'contact_note' => str_replace('\n', "\n", $env('PB_CONTACT_NOTE')),
        'footer' => str_replace('\n', "\n", $env('PB_FOOTER')),
        'imprint_url' => $env('PB_IMPRINT_URL'),
        'privacy_url' => $env('PB_PRIVACY_URL'),
        'overview' => $env('PB_OVERVIEW') === '' ? '' : ($isTrue($env('PB_OVERVIEW')) ? '1' : '0'),
    ],
];
