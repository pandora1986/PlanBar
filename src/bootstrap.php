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

define('TB_WURZEL', dirname(__DIR__));
const TB_VERSION = '1.0.0';

require __DIR__ . '/hilfen.php';
require __DIR__ . '/Db.php';
require __DIR__ . '/Ical.php';
require __DIR__ . '/CalDav.php';
require __DIR__ . '/Slots.php';
require __DIR__ . '/Felder.php';
require __DIR__ . '/Mailer.php';
require __DIR__ . '/Buchung.php';
require __DIR__ . '/Nutzer.php';
require __DIR__ . '/Auth.php';
require __DIR__ . '/Vorlagen.php';
require __DIR__ . '/ansicht.php';

function config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $standard = [
        'basis_url' => '',
        'zeitzone' => 'Europe/Berlin',
        // Buchungen anderer Aktionen derselben Person sperren die Zeit
        'andere_aktionen_sperren' => true,
        // Ist basis_url leer, werden nur Anfragen an diese Hosts angenommen
        'vertraute_hosts' => ['localhost', '127.0.0.1', '[::1]'],
        'daten_dir' => TB_WURZEL . '/var',
        'admin' => ['benutzer' => 'admin', 'passwort_hash' => ''],
        'caldav' => ['benutzer' => '', 'passwort' => ''],
        'schluessel' => '',
        'mail' => [
            'testmodus' => true,
            'absender' => 'termine@example.invalid',
            'absender_name' => 'Terminbuchung',
            'smtp_host' => '',
            'smtp_port' => 587,
            'smtp_sicherheit' => 'tls',
            'smtp_benutzer' => '',
            'smtp_passwort' => '',
        ],
        'einbetten_erlaubt' => [],
        // Vorgaben für die Einstellungen der Nutzerverwaltung, solange dort nichts gespeichert ist
        // (firma, logo_url, farbe, kontakt_hinweis, fusszeile, impressum_url, datenschutz_url)
        'vorgaben' => [],
    ];
    $datei = getenv('TB_CONFIG') ?: TB_WURZEL . '/config.php';
    $eigen = is_file($datei) ? require $datei : [];
    if (!is_array($eigen)) {
        $eigen = [];
    }
    $config = array_replace_recursive($standard, $eigen);
    // Listen nicht zusammenführen, sondern ersetzen
    if (isset($eigen['einbetten_erlaubt'])) {
        $config['einbetten_erlaubt'] = (array) $eigen['einbetten_erlaubt'];
    }
    if (isset($eigen['vertraute_hosts'])) {
        $config['vertraute_hosts'] = (array) $eigen['vertraute_hosts'];
    }
    return $config;
}

date_default_timezone_set(config()['zeitzone']);

// Ohne feste Adresse stammen alle Links aus dem Host-Header. Den wählt der Absender frei, deshalb nur vertraute Hosts.
if (PHP_SAPI !== 'cli' && (string) config()['basis_url'] === ''
    && !host_vertraut((string) ($_SERVER['HTTP_HOST'] ?? ''), config()['vertraute_hosts'])) {
    foreach (ungueltige_vertraute_hosts(config()['vertraute_hosts']) as $eintrag) {
        protokoll("Einstellung vertraute_hosts: „{$eintrag}“ ist kein Hostname. Bitte nur den Namen ohne http://, Port und Pfad eintragen, z. B. intern.example.de.");
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('PlanBar ist noch nicht fertig eingerichtet. Bitte tragen Sie die öffentliche Adresse ein: '
        . 'TB_BASIS_URL (Docker) bzw. basis_url in config.php.');
}
mb_internal_encoding('UTF-8');
