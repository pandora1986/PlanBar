<?php
// Vorlage: als config.php neben src/ ablegen (nicht im Webroot, nicht ins Repo).
return [
    // Öffentliche Adresse des Webroots ohne „/“ am Ende. Für jede Installation unter einem eigenen Namen Pflicht.
    // Leer funktionieren nur Aufrufe an die Hosts aus „vertraute_hosts“ (Vorgabe: localhost, 127.0.0.1, [::1]),
    // z. B. 'vertraute_hosts' => ['127.0.0.1', 'intern.example.de'] für einen Test im eigenen Netz.
    'basis_url' => 'https://termine.example.de',

    'zeitzone' => 'Europe/Berlin',

    // true = Eine Buchung sperrt die Zeit auch in allen anderen Aktionen derselben Person.
    // false = Aktionen einer Person laufen parallel (z. B. getrennte Räume oder Teams); dann sperrt nur der Kalender.
    'andere_aktionen_sperren' => true,

    // Admin-Zugang. Hash erzeugen: php bin/admin-hash.php
    'admin' => [
        'benutzer' => 'admin',
        'passwort_hash' => '',
    ],

    // Schlüssel, mit dem die Nextcloud-App-Passwörter der Mitarbeiter verschlüsselt gespeichert werden.
    // Einmal erzeugen und nie mehr ändern (sonst müssen alle Mitarbeiter ihr App-Passwort neu eintragen):
    //   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
    'schluessel' => '',

    // Optional: zentraler Nextcloud-Zugang als Ersatz für Mitarbeiter ohne eigenen Zugang. Normalerweise leer lassen.
    'caldav' => [
        'benutzer' => '',
        'passwort' => '',
    ],

    'mail' => [
        'testmodus' => true,                 // true = Mails nur unter var/mails/ ablegen, nichts versenden
        'absender' => 'termine@example.de',
        'absender_name' => 'Terminbuchung',  // wird durch „Firmenname“ aus den Einstellungen ersetzt
        'smtp_host' => '',                   // leer = PHP mail() (Hetzner-Webhosting)
        'smtp_port' => 587,
        'smtp_sicherheit' => 'tls',          // tls (STARTTLS) | ssl | keine
        'smtp_benutzer' => '',
        'smtp_passwort' => '',
    ],

    // Optional: Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen (Nextcloud „Externe Seiten“).
    // Üblich ist die Pflege in der Nutzerverwaltung unter Einstellungen; Einträge hier gelten zusätzlich.
    // Die öffentlichen Buchungsseiten dürfen immer überall eingebettet werden.
    'einbetten_erlaubt' => [],

    // Optional: Vorgaben für die Einstellungen der Nutzerverwaltung (/admin/ → Einstellungen).
    // Dort gespeicherte Werte haben Vorrang. Leer lassen, wenn alles über die Oberfläche gepflegt wird.
    'vorgaben' => [
        'firma' => '',
        'logo_url' => '',
        'farbe' => '',            // #rrggbb
        'kontakt_hinweis' => '',
        'fusszeile' => '',
        'impressum_url' => '',
        'datenschutz_url' => '',
    ],
];
