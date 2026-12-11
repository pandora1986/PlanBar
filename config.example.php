<?php
// Vorlage: als config.php neben src/ ablegen (nicht im Webroot, nicht ins Repo).
return [
    // Öffentliche Adresse des Webroots ohne „/“ am Ende. Für jede Installation unter einem eigenen Namen Pflicht.
    // Leer funktionieren nur Aufrufe an die Hosts aus „trusted_hosts“ (Vorgabe: localhost, 127.0.0.1, [::1]),
    // z. B. 'trusted_hosts' => ['127.0.0.1', 'intern.example.de'] für einen Test im eigenen Netz.
    'base_url' => 'https://termine.example.de',

    'timezone' => 'Europe/Berlin',

    // true = Eine Buchung sperrt die Zeit auch in allen anderen Aktionen derselben Person.
    // false = Aktionen einer Person laufen parallel (z. B. getrennte Räume oder Teams); dann sperrt nur der Kalender.
    'block_other_event_types' => true,

    // Admin-Zugang. Hash erzeugen: php bin/admin-hash.php
    'admin' => [
        'user' => 'admin',
        'password_hash' => '',
    ],

    // Schlüssel, mit dem die CalDAV-Passwörter der Mitarbeiter (z. B. Nextcloud-App-Passwörter) verschlüsselt gespeichert werden.
    // Einmal erzeugen und nie mehr ändern (sonst müssen alle Mitarbeiter ihr App-Passwort neu eintragen):
    //   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
    'secret_key' => '',

    // Optional: zentraler CalDAV-Zugang als Ersatz für Mitarbeiter ohne eigenen Zugang. Normalerweise leer lassen.
    'caldav' => [
        'user' => '',
        'password' => '',
    ],

    'mail' => [
        'test_mode' => true,                 // true = Mails nur unter var/mails/ ablegen, nichts versenden
        'sender' => 'termine@example.de',
        'sender_name' => 'PlanBar',        // wird durch „Firmenname“ aus den Einstellungen ersetzt
        'smtp_host' => '',                   // leer = PHP mail() (Hetzner-Webhosting)
        'smtp_port' => 587,
        'smtp_security' => 'tls',          // tls (STARTTLS) | ssl | none
        'smtp_user' => '',
        'smtp_password' => '',
    ],

    // Optional: Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen (z. B. Nextcloud „Externe Seiten“).
    // Üblich ist die Pflege in der Nutzerverwaltung unter Einstellungen; Einträge hier gelten zusätzlich.
    // Die öffentlichen Buchungsseiten dürfen immer überall eingebettet werden.
    'embed_allowed' => [],

    // Optional: Vorgaben für die Einstellungen der Nutzerverwaltung (/admin/ → Einstellungen).
    // Dort gespeicherte Werte haben Vorrang. Leer lassen, wenn alles über die Oberfläche gepflegt wird.
    'presets' => [
        'company' => '',
        'logo_url' => '',
        'color' => '',            // #rrggbb
        'contact_note' => '',
        'footer' => '',
        'imprint_url' => '',
        'privacy_url' => '',
    ],
];
