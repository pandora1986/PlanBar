<?php
declare(strict_types=1);

// config.php im Docker-Image: liest alle Einstellungen aus Umgebungsvariablen.
// Die Variablen kommen per env_file aus .env (Vorlage: deploy/env.example).
// Webhosting und Staging verwenden weiterhin eine normale config.php (Vorlage: config.example.php).

$env = static function (string $name, string $standard = ''): string {
    $wert = getenv($name);
    return $wert === false ? $standard : trim($wert);
};
$ja = static fn (string $wert): bool => !in_array(strtolower($wert), ['0', 'false', 'nein', 'no', 'off', ''], true);

$vertrauteHosts = array_values(array_filter(preg_split('/[\s,]+/', $env('TB_VERTRAUTE_HOSTS')) ?: []));

return [
    // Ohne Angabe gilt die Vorgabe aus src/bootstrap.php
    ...($vertrauteHosts ? ['vertraute_hosts' => $vertrauteHosts] : []),
    'basis_url' => rtrim($env('TB_BASIS_URL'), '/'),
    'zeitzone' => $env('TB_ZEITZONE', 'Europe/Berlin'),
    'andere_aktionen_sperren' => $ja($env('TB_ANDERE_AKTIONEN_SPERREN', 'true')),
    'admin' => [
        'benutzer' => $env('TB_ADMIN_BENUTZER', 'admin'),
        'passwort_hash' => $env('TB_ADMIN_PASSWORT_HASH'),
    ],
    'schluessel' => $env('TB_SCHLUESSEL'),
    'caldav' => [
        'benutzer' => $env('TB_CALDAV_BENUTZER'),
        'passwort' => $env('TB_CALDAV_PASSWORT'),
    ],
    'mail' => [
        'testmodus' => $ja($env('TB_MAIL_TESTMODUS', 'true')),
        'absender' => $env('TB_MAIL_ABSENDER', 'termine@example.invalid'),
        'absender_name' => $env('TB_MAIL_ABSENDER_NAME', 'Terminbuchung'),
        'smtp_host' => $env('TB_SMTP_HOST'),
        'smtp_port' => (int) $env('TB_SMTP_PORT', '587'),
        'smtp_sicherheit' => $env('TB_SMTP_SICHERHEIT', 'tls'),
        'smtp_benutzer' => $env('TB_SMTP_BENUTZER'),
        'smtp_passwort' => $env('TB_SMTP_PASSWORT'),
    ],
    // Mehrere Adressen durch Komma oder Leerzeichen trennen
    'einbetten_erlaubt' => array_values(array_filter(preg_split('/[\s,]+/', $env('TB_EINBETTEN_ERLAUBT')) ?: [])),
    // Vorgaben für die Einstellungen der Nutzerverwaltung. Was dort gespeichert wird, hat Vorrang.
    'vorgaben' => [
        'firma' => $env('TB_FIRMA'),
        'logo_url' => $env('TB_LOGO_URL'),
        'farbe' => $env('TB_FARBE'),
        'kontakt_hinweis' => str_replace('\n', "\n", $env('TB_KONTAKT_HINWEIS')),
        'fusszeile' => str_replace('\n', "\n", $env('TB_FUSSZEILE')),
        'impressum_url' => $env('TB_IMPRESSUM_URL'),
        'datenschutz_url' => $env('TB_DATENSCHUTZ_URL'),
        'uebersicht' => $env('TB_UEBERSICHT') === '' ? '' : ($ja($env('TB_UEBERSICHT')) ? '1' : '0'),
    ],
];
