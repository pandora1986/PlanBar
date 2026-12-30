<?php
declare(strict_types=1);

/*
 * Gemeinsamer Einstieg für öffentliche Seiten, Admin-Bereich und CLI-Skripte.
 * Verzeichnisaufbau (lokal, Webhosting, Docker und Staging gleich):
 *   <wurzel>/config.php   Zugangsdaten (nicht im Repo)
 *   <wurzel>/src/         Code
 *   <wurzel>/var/         SQLite-Datenbank, Mail-Protokoll im Testmodus
 *   <wurzel>/public/ bzw. html/   Webroot
 */

define('PB_ROOT', dirname(__DIR__));
const PB_VERSION = '2.2.0';

require __DIR__ . '/helpers.php';
require __DIR__ . '/Db.php';
require __DIR__ . '/Ical.php';
require __DIR__ . '/CalDav.php';
require __DIR__ . '/Slots.php';
require __DIR__ . '/Fields.php';
require __DIR__ . '/Mailer.php';
require __DIR__ . '/Booking.php';
require __DIR__ . '/Event.php';
require __DIR__ . '/Http.php';
require __DIR__ . '/Stripe.php';
require __DIR__ . '/Sevdesk.php';
require __DIR__ . '/Payments.php';
require __DIR__ . '/User.php';
require __DIR__ . '/Auth.php';
require __DIR__ . '/Templates.php';
require __DIR__ . '/view.php';

function config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $defaults = [
        'base_url' => '',
        'timezone' => 'Europe/Berlin',
        // Buchungen anderer Aktionen derselben Person sperren die Zeit
        'block_other_event_types' => true,
        // Ist base_url leer, werden nur Anfragen an diese Hosts angenommen
        'trusted_hosts' => ['localhost', '127.0.0.1', '[::1]'],
        'data_dir' => PB_ROOT . '/var',
        'admin' => ['user' => 'admin', 'password_hash' => ''],
        'caldav' => ['user' => '', 'password' => ''],
        'secret_key' => '',
        'mail' => [
            'test_mode' => true,
            'sender' => 'termine@example.invalid',
            'sender_name' => 'PlanBar',
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_security' => 'tls',
            'smtp_user' => '',
            'smtp_password' => '',
        ],
        'embed_allowed' => [],
        // Vorgaben für die Einstellungen der Nutzerverwaltung, solange dort nichts gespeichert ist
        // (firma, logo_url, farbe, contact_note, fusszeile, imprint_url, privacy_url)
        'presets' => [],
        // Online-Zahlung und Rechnung (Zusatzmodul). Gesetzte Werte haben Vorrang vor der Nutzerverwaltung und sperren dort das Feld.
        // sevdesk_api_url = 'simulation': Nachbildung von sevDesk (Tests, Staging)
        'payments' => [
            'stripe_key' => '',
            'stripe_webhook_secret' => '',
            'sevdesk_token' => '',
            'sevdesk_payment_method' => '',
            'sevdesk_check_account' => '',
            'sevdesk_user' => '',
            'tax_rate' => '',
            'stripe_api_url' => '',
            'sevdesk_api_url' => '',
        ],
    ];
    $file = getenv('PB_CONFIG') ?: PB_ROOT . '/config.php';
    $own = is_file($file) ? require $file : [];
    if (!is_array($own)) {
        $own = [];
    }
    $config = array_replace_recursive($defaults, $own);
    // Listen nicht zusammenführen, sondern ersetzen
    if (isset($own['embed_allowed'])) {
        $config['embed_allowed'] = (array) $own['embed_allowed'];
    }
    if (isset($own['trusted_hosts'])) {
        $config['trusted_hosts'] = (array) $own['trusted_hosts'];
    }
    return $config;
}

date_default_timezone_set(config()['timezone']);

// Ohne feste Adresse stammen alle Links aus dem Host-Header. Den wählt der Absender frei, deshalb nur vertraute Hosts.
if (PHP_SAPI !== 'cli' && (string) config()['base_url'] === ''
    && !is_trusted_host((string) ($_SERVER['HTTP_HOST'] ?? ''), config()['trusted_hosts'])) {
    foreach (invalid_trusted_hosts(config()['trusted_hosts']) as $entry) {
        log_error("Einstellung trusted_hosts: „{$entry}“ ist kein Hostname. Bitte nur den Namen ohne http://, Port und Pfad eintragen, z. B. intern.example.de.");
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('PlanBar ist noch nicht fertig eingerichtet. Bitte tragen Sie die öffentliche Adresse ein: '
        . 'PB_BASE_URL (Docker) bzw. base_url in config.php.');
}
mb_internal_encoding('UTF-8');
