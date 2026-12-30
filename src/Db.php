<?php
declare(strict_types=1);

/** SQLite-Zugriff mit automatischer Migration. Datei: <data_dir>/planbar.sqlite (bis PlanBar 1: termine.sqlite) */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $dir = config()['data_dir'];
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException("Datenverzeichnis $dir lässt sich nicht anlegen.");
        }
        // Falls var/ versehentlich im Webroot landet
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        // Datenbank aus PlanBar 1 übernehmen
        if (!is_file($dir . '/planbar.sqlite') && is_file($dir . '/termine.sqlite')) {
            rename($dir . '/termine.sqlite', $dir . '/planbar.sqlite');
        }
        $pdo = new PDO('sqlite:' . $dir . '/planbar.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        self::$pdo = $pdo;
        self::migrate($pdo);
        return $pdo;
    }

    private static function migrate(PDO $pdo): void
    {
        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version === 0) {
            self::createSchema($pdo);
            $version = 5;
        }
        if ($version < 4) {
            self::migrateLegacy($pdo, $version);
        }
        if ($version < 5) {
            self::migrateToEnglish($pdo);
        }
        if ($version < 6) {
            self::addEvents($pdo);
        }
        if ($version < 7) {
            self::addPayments($pdo);
        }
        if ($version < 8) {
            self::moveCalendarToUsers($pdo);
        }
        if ($version < 9) {
            self::renameTemplateCss($pdo);
        }
    }

    private const LEGACY_CSS_CLASSES = [
        'abmelden' => 'logout', 'absage' => 'cancel-menu', 'abstand' => 'spaced', 'admin-inhalt' => 'admin-main',
        'admin-kopf' => 'admin-header', 'aktionen' => 'actions', 'aktionen-kurz' => 'event-type-list', 'aktionen-zelle' => 'actions-cell',
        'aktionsliste' => 'action-list', 'aktiv' => 'active', 'angaben' => 'answers', 'anmeldung' => 'login-form',
        'ausgewaehlt' => 'selected', 'balken' => 'bar', 'bedienung' => 'controls', 'belegung' => 'occupancy', 'breit2' => 'span2',
        'breit3' => 'span3', 'buchung' => 'booking', 'buchungen' => 'bookings', 'datum' => 'date', 'eingabe' => 'setting-input',
        'einheit' => 'unit', 'einleitung' => 'intro', 'einstellungen-liste' => 'settings-list', 'einstellzeile' => 'setting-row',
        'einzel' => 'single', 'entfernen' => 'remove', 'erfolg-symbol' => 'success-icon', 'erklaerung' => 'explanation',
        'erledigt' => 'done', 'fehler' => 'error', 'feld' => 'field', 'feld-fehler' => 'field-error', 'feld-griff' => 'drag-handle',
        'feld-hinweis' => 'field-hint', 'feld-hinweistext' => 'field-notice', 'feld-reihe' => 'field-row', 'feldkarte' => 'field-card',
        'feldkarte-fuss' => 'field-card-footer', 'firma' => 'company', 'frei' => 'free', 'fuss' => 'footer', 'gaesteliste' => 'guest-list',
        'gedimmt' => 'muted', 'gefahr' => 'danger', 'gefahrzone' => 'danger-zone', 'gewaehlt' => 'chosen', 'haken' => 'check',
        'hat-fehler' => 'has-error', 'hilfe' => 'help', 'hinweis-achtung' => 'hint-warning', 'kalender' => 'calendar',
        'kalender-eigen' => 'calendar-own', 'kalender-wahl' => 'calendar-choice', 'karte' => 'card', 'kasten' => 'box', 'klein' => 'small',
        'knopf' => 'btn', 'knopfgruppe' => 'btn-group', 'kopf' => 'header', 'leer' => 'empty', 'leer-block' => 'empty-block',
        'legende' => 'legend', 'leiste' => 'toolbar', 'leiste-einfach' => 'button-row', 'link-klein' => 'link-small', 'links' => 'left',
        'liste' => 'list', 'mail-kopf' => 'mail-header', 'mailliste' => 'mail-list', 'marke' => 'brand', 'marke-grau' => 'badge-grey',
        'marke-gruen' => 'badge-green', 'marke-rot' => 'badge-red', 'meldung' => 'alert', 'mit-einheit' => 'with-unit',
        'mit-praefix' => 'with-prefix', 'monat' => 'month', 'monat-kopf' => 'month-header', 'monat-name' => 'month-name',
        'monat-nav' => 'month-nav', 'monat-tabelle' => 'month-table', 'muster' => 'swatch', 'nr' => 'num', 'pflicht' => 'required',
        'primaer' => 'primary', 'rahmen' => 'wrap', 'raster2' => 'grid2', 'raster3' => 'grid3', 'raster4' => 'grid4',
        'schalter' => 'toggle', 'schmal' => 'narrow', 'schritte' => 'steps', 'sortiert-gerade' => 'sorting', 'sortierung' => 'sort-order',
        'standard-knopf' => 'default-btn', 'storniert' => 'cancelled', 'summe' => 'total', 'tabelle-scroll' => 'table-scroll',
        'tag-knopf' => 'day-btn', 'tag-leer' => 'day-empty', 'tagesliste' => 'day-list', 'tagzeile' => 'day-row',
        'terminwahl' => 'slot-picker', 'titelzeile' => 'title-row', 'uebersicht' => 'summary', 'ueberzeile' => 'overline',
        'va-ablauf' => 'event-agenda', 'va-bild' => 'event-image', 'va-bildvorschau' => 'event-image-preview',
        'va-fakten' => 'event-facts', 'va-referenten' => 'event-speakers', 'va-untertitel' => 'event-subtitle', 'vor' => 'next',
        'vorlage' => 'template', 'vorlage-karte' => 'template-card', 'vorlage-muster' => 'template-swatch',
        'vorlage-text' => 'template-text', 'vorlagen-liste' => 'template-list', 'vorschau' => 'preview', 'wahl' => 'choice',
        'wahl-option' => 'choice-option', 'warnung' => 'warning', 'wer' => 'user-name', 'wochenende' => 'weekend',
        'wochentage' => 'weekdays', 'zahl' => 'number', 'zeile' => 'row', 'zeit' => 'time', 'zeiten' => 'times',
        'zeiten-tag' => 'times-day', 'zeitfenster' => 'time-windows', 'zieht' => 'dragging', 'zugangsdaten' => 'credentials',
        'zuordnen' => 'assign', 'zurueck' => 'prev',
    ];

    private const LEGACY_CSS_VARIABLES = [
        'akzent' => 'accent', 'akzent2' => 'accent2', 'fehler' => 'error', 'fehler-grund' => 'error-bg', 'flaeche' => 'surface',
        'gedimmt' => 'muted', 'grau' => 'grey', 'grund' => 'bg', 'kopf-grund' => 'header-bg', 'kopf-text' => 'header-text',
        'linie' => 'line', 'ok-grund' => 'ok-bg', 'radius-klein' => 'radius-small', 'ueberschrift' => 'heading', 'warnung' => 'warning',
        'warnung-grund' => 'warning-bg',
    ];

    /** CSS of a template with the class and variable names used before version 9. */
    public static function renameLegacyCss(string $css): string
    {
        $css = preg_replace('/\\.vorlage-(\\d+)(?![\\w-])/', '.template-$1', $css);
        $names = self::LEGACY_CSS_CLASSES;
        uksort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $old => $new) {
            $css = preg_replace('/\\.' . preg_quote($old, '/') . '(?![\\w-])/', '.' . $new, $css);
        }
        foreach (self::LEGACY_CSS_VARIABLES as $old => $new) {
            $css = preg_replace('/--' . preg_quote($old, '/') . '(?![\\w-])/', '--' . $new, $css);
        }
        return $css;
    }

    private static function renameTemplateCss(PDO $pdo): void
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 9) {
                $update = $pdo->prepare('UPDATE templates SET data = ? WHERE id = ?');
                foreach ($pdo->query('SELECT id, data FROM templates')->fetchAll(PDO::FETCH_ASSOC) as $t) {
                    $data = json_decode((string) $t['data'], true);
                    if (is_array($data) && isset($data['css']) && is_string($data['css'])) {
                        $data['css'] = self::renameLegacyCss($data['css']);
                        $update->execute([json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $t['id']]);
                    }
                }
                $pdo->exec('PRAGMA user_version = 9');
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Version 8: Kalender-Adressen gehören in das Profil des Mitarbeiters (users.calendar_url/conflict_urls), nicht mehr
     * in jede Aktion. event_types.calendar_mode: 'profile' = Kalender aus dem Profil, 'none' = kein Kalender,
     * 'own' = eigener Kalender nur für diese Aktion (event_types.calendar_url/conflict_urls).
     * Übernahme: Je Mitarbeiter wird der Kalender seiner zuletzt angelegten aktiven Aktion das Profil. Aktionen mit genau
     * diesem Kalender nutzen danach das Profil, abweichende behalten ihren eigenen, Aktionen ohne Kalender bleiben ohne.
     * bookings.calendar_url merkt sich, in welchen Kalender ein Termin eingetragen wurde (für das spätere Entfernen).
     */
    private static function moveCalendarToUsers(PDO $pdo): void
    {
        // Web und Worker starten nach einem Deploy gleichzeitig: nur einer stellt um
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() < 8) {
                self::moveCalendarSteps($pdo);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    private static function moveCalendarSteps(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            ALTER TABLE users ADD COLUMN calendar_url TEXT NOT NULL DEFAULT '';
            ALTER TABLE users ADD COLUMN conflict_urls TEXT NOT NULL DEFAULT '';
            ALTER TABLE event_types ADD COLUMN calendar_mode TEXT NOT NULL DEFAULT 'profile';
            ALTER TABLE bookings ADD COLUMN calendar_url TEXT NOT NULL DEFAULT '';
            UPDATE bookings SET calendar_url = COALESCE((SELECT a.calendar_url FROM event_types a WHERE a.id = bookings.event_type_id), '')
                WHERE calendar_status <> 'off';
            UPDATE event_types SET calendar_mode = 'none' WHERE kind <> 'appointment';
            SQL);
        $source = $pdo->prepare("SELECT calendar_url, conflict_urls FROM event_types
            WHERE user_id = ? AND kind = 'appointment' AND calendar_url <> '' ORDER BY active DESC, id DESC LIMIT 1");
        foreach ($pdo->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN) as $userId) {
            $source->execute([$userId]);
            $c = $source->fetch(PDO::FETCH_ASSOC);
            if (!$c) {
                continue;
            }
            $pdo->prepare('UPDATE users SET calendar_url = ?, conflict_urls = ? WHERE id = ?')
                ->execute([$c['calendar_url'], $c['conflict_urls'], $userId]);
            // Aktionen, die bisher bewusst ohne Kalender liefen, bleiben ohne (sonst kämen ihre Termine jetzt in den Kalender)
            $pdo->prepare("UPDATE event_types SET calendar_mode = 'none' WHERE user_id = ? AND kind = 'appointment'
                AND calendar_url = '' AND conflict_urls = ''")->execute([$userId]);
            $pdo->prepare("UPDATE event_types SET calendar_url = '', conflict_urls = '' WHERE user_id = ? AND kind = 'appointment'
                AND calendar_url = ? AND conflict_urls = ?")->execute([$userId, $c['calendar_url'], $c['conflict_urls']]);
        }
        $pdo->exec(<<<'SQL'
            UPDATE event_types SET calendar_mode = 'own' WHERE kind = 'appointment' AND (calendar_url <> '' OR conflict_urls <> '');
            PRAGMA user_version = 8;
            SQL);
    }

    /**
     * Version 7: Online-Zahlung (Stripe) und Rechnungen (sevDesk) für Veranstaltungen, siehe docs/konzept-eventbuchung-stripe-sevdesk.md.
     * Eine Anmeldung mit Zahlung hat bis zur Zahlung bookings.status = 'pending_payment' und danach 'confirmed';
     * eine nicht bezahlte Reservierung wird 'expired'. Zahlung und Rechnungsstand stehen in payments (1:1 zur Buchung).
     */
    private static function addPayments(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS payments (
                id INTEGER PRIMARY KEY,
                booking_id INTEGER NOT NULL UNIQUE REFERENCES bookings(id) ON DELETE CASCADE,
                amount_cents INTEGER NOT NULL,
                currency TEXT NOT NULL DEFAULT 'eur',
                status TEXT NOT NULL DEFAULT 'open',
                test_mode INTEGER NOT NULL DEFAULT 0,
                stripe_session TEXT NOT NULL DEFAULT '',
                stripe_payment_intent TEXT NOT NULL DEFAULT '',
                expires INTEGER NOT NULL DEFAULT 0,
                paid_at INTEGER,
                refund_cents INTEGER NOT NULL DEFAULT 0,
                refunded_at INTEGER,
                company TEXT NOT NULL DEFAULT '',
                vat_id TEXT NOT NULL DEFAULT '',
                street TEXT NOT NULL DEFAULT '',
                postal_code TEXT NOT NULL DEFAULT '',
                city TEXT NOT NULL DEFAULT '',
                country TEXT NOT NULL DEFAULT 'Deutschland',
                sevdesk_contact TEXT NOT NULL DEFAULT '',
                sevdesk_invoice TEXT NOT NULL DEFAULT '',
                invoice_number TEXT NOT NULL DEFAULT '',
                invoice_step TEXT NOT NULL DEFAULT '',
                sevdesk_credit_note TEXT NOT NULL DEFAULT '',
                credit_note_number TEXT NOT NULL DEFAULT '',
                credit_step TEXT NOT NULL DEFAULT '',
                job_error TEXT NOT NULL DEFAULT '',
                job_attempts INTEGER NOT NULL DEFAULT 0,
                job_next INTEGER NOT NULL DEFAULT 0,
                created INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS payments_status ON payments (status, expires);
            CREATE INDEX IF NOT EXISTS payments_session ON payments (stripe_session);
            CREATE INDEX IF NOT EXISTS payments_intent ON payments (stripe_payment_intent);
            CREATE TABLE IF NOT EXISTS stripe_events (
                id TEXT PRIMARY KEY,
                type TEXT NOT NULL,
                received INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS sevdesk_contacts (
                lookup TEXT PRIMARY KEY,
                contact_id TEXT NOT NULL,
                created INTEGER NOT NULL
            );
            PRAGMA user_version = 7;
            SQL);
    }

    /**
     * Version 6: Veranstaltungen. Eine Aktion der Art „event“ hat einen festen Termin, ein Platzkontingent und Inhalte
     * für eine öffentliche Übersicht (Tabelle events). Eine Buchung (Anmeldung) kann mehrere Personen umfassen.
     */
    private static function addEvents(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            ALTER TABLE event_types ADD COLUMN kind TEXT NOT NULL DEFAULT 'appointment';
            ALTER TABLE bookings ADD COLUMN persons INTEGER NOT NULL DEFAULT 1;
            CREATE TABLE IF NOT EXISTS events (
                event_type_id INTEGER PRIMARY KEY REFERENCES event_types(id) ON DELETE CASCADE,
                status TEXT NOT NULL DEFAULT 'draft',
                category TEXT NOT NULL DEFAULT '',
                subtitle TEXT NOT NULL DEFAULT '',
                summary TEXT NOT NULL DEFAULT '',
                audience TEXT NOT NULL DEFAULT '',
                start INTEGER NOT NULL,
                end INTEGER NOT NULL,
                doors_open INTEGER,
                registration_deadline INTEGER,
                venue TEXT NOT NULL DEFAULT '',
                street TEXT NOT NULL DEFAULT '',
                postal_code TEXT NOT NULL DEFAULT '',
                city TEXT NOT NULL DEFAULT '',
                venue_note TEXT NOT NULL DEFAULT '',
                image TEXT NOT NULL DEFAULT '',
                agenda TEXT NOT NULL DEFAULT '',
                speakers TEXT NOT NULL DEFAULT '',
                capacity INTEGER NOT NULL DEFAULT 20,
                max_persons INTEGER NOT NULL DEFAULT 2,
                price_cents INTEGER NOT NULL DEFAULT 0,
                price_note TEXT NOT NULL DEFAULT '',
                updated INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS events_start ON events (status, start);
            PRAGMA user_version = 6;
            SQL);
    }

    /** Neue Datenbank: Schema in der aktuellen Fassung (Version 5) und Beispiel-Vorlagen. */
    private static function createSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE settings (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                name TEXT NOT NULL,
                email TEXT NOT NULL DEFAULT '',
                password_hash TEXT NOT NULL DEFAULT '',
                must_change_password INTEGER NOT NULL DEFAULT 1,
                active INTEGER NOT NULL DEFAULT 1,
                caldav_user TEXT NOT NULL DEFAULT '',
                caldav_password TEXT NOT NULL DEFAULT '',
                created INTEGER NOT NULL DEFAULT 0,
                last_login INTEGER
            );
            CREATE TABLE templates (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                data TEXT NOT NULL DEFAULT '{}',
                created INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE event_types (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                intro TEXT NOT NULL DEFAULT '',
                location TEXT NOT NULL DEFAULT '',
                duration INTEGER NOT NULL DEFAULT 30,
                interval INTEGER NOT NULL DEFAULT 30,
                buffer INTEGER NOT NULL DEFAULT 0,
                lead_time INTEGER NOT NULL DEFAULT 12,
                seats INTEGER NOT NULL DEFAULT 1,
                cancel_hours INTEGER NOT NULL DEFAULT 24,
                calendar_url TEXT NOT NULL DEFAULT '',
                conflict_urls TEXT NOT NULL DEFAULT '',
                notification TEXT NOT NULL DEFAULT '',
                confirmation TEXT NOT NULL DEFAULT '',
                active INTEGER NOT NULL DEFAULT 1,
                created INTEGER NOT NULL DEFAULT 0,
                user_id INTEGER REFERENCES users(id),
                template_id INTEGER REFERENCES templates(id) ON DELETE SET NULL
            );
            CREATE INDEX event_types_user ON event_types (user_id);
            CREATE TABLE time_windows (
                id INTEGER PRIMARY KEY,
                event_type_id INTEGER NOT NULL REFERENCES event_types(id) ON DELETE CASCADE,
                date_from TEXT NOT NULL,
                date_to TEXT NOT NULL,
                time_from TEXT NOT NULL,
                time_to TEXT NOT NULL,
                weekdays TEXT NOT NULL DEFAULT '1234567'
            );
            CREATE TABLE fields (
                id INTEGER PRIMARY KEY,
                event_type_id INTEGER NOT NULL REFERENCES event_types(id) ON DELETE CASCADE,
                sort_order INTEGER NOT NULL DEFAULT 0,
                step TEXT NOT NULL DEFAULT 'data',
                type TEXT NOT NULL DEFAULT 'text',
                label TEXT NOT NULL,
                options TEXT NOT NULL DEFAULT '',
                required INTEGER NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE bookings (
                id INTEGER PRIMARY KEY,
                event_type_id INTEGER NOT NULL REFERENCES event_types(id),
                start INTEGER NOT NULL,
                end INTEGER NOT NULL,
                name TEXT NOT NULL,
                email TEXT NOT NULL,
                answers TEXT NOT NULL DEFAULT '[]',
                uid TEXT NOT NULL UNIQUE,
                token TEXT NOT NULL UNIQUE,
                status TEXT NOT NULL DEFAULT 'confirmed',
                calendar_status TEXT NOT NULL DEFAULT '',
                created INTEGER NOT NULL,
                cancelled INTEGER
            );
            CREATE INDEX bookings_time ON bookings (event_type_id, status, start);
            CREATE TABLE throttle (
                kind TEXT NOT NULL,
                ip TEXT NOT NULL,
                time INTEGER NOT NULL
            );
            CREATE INDEX throttle_idx ON throttle (kind, ip, time);
            SQL);
        $st = $pdo->prepare('INSERT INTO templates (name, data, created) VALUES (?, ?, ?)');
        foreach (Templates::bundled() as $v) {
            $row = Templates::toRow($v);
            $st->execute([$row['name'], $row['data'], time()]);
        }
        $pdo->exec('PRAGMA user_version = 5');
    }

    /** Alte Migrationen 1–4 (deutsches Schema), nur für Datenbanken aus Versionen vor PlanBar 2. */
    private static function migrateLegacy(PDO $pdo, int $version): void
    {
        if ($version < 2) {
            // Mitarbeiter-Konten; jede Aktion gehört einem Mitarbeiter
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS nutzer (
                    id INTEGER PRIMARY KEY,
                    benutzername TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL DEFAULT '',
                    passwort_hash TEXT NOT NULL DEFAULT '',
                    passwort_aendern INTEGER NOT NULL DEFAULT 1,
                    aktiv INTEGER NOT NULL DEFAULT 1,
                    caldav_benutzer TEXT NOT NULL DEFAULT '',
                    caldav_passwort TEXT NOT NULL DEFAULT '',
                    erstellt INTEGER NOT NULL DEFAULT 0,
                    letzte_anmeldung INTEGER
                );
                ALTER TABLE aktionen ADD COLUMN nutzer_id INTEGER REFERENCES nutzer(id);
                CREATE INDEX IF NOT EXISTS aktionen_nutzer ON aktionen (nutzer_id);
                PRAGMA user_version = 2;
                SQL);
        }
        if ($version < 3) {
            // Design-Vorlagen für die Buchungsseiten; jede Aktion kann eine wählen
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS vorlagen (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL,
                    daten TEXT NOT NULL DEFAULT '{}',
                    erstellt INTEGER NOT NULL DEFAULT 0
                );
                ALTER TABLE aktionen ADD COLUMN vorlage_id INTEGER REFERENCES vorlagen(id) ON DELETE SET NULL;
                SQL);
            if ((int) $pdo->query('SELECT COUNT(*) FROM vorlagen')->fetchColumn() === 0) {
                $st = $pdo->prepare('INSERT INTO vorlagen (name, daten, erstellt) VALUES (?, ?, ?)');
                foreach (Templates::bundled() as $v) {
                    $row = Templates::toRow($v);
                    $st->execute([$row['name'], $row['data'], time()]);
                }
            }
            $pdo->exec('PRAGMA user_version = 3');
        }
        if ($version < 4) {
            // Anmeldename = E-Mail-Adresse. Konten ohne E-Mail oder mit bereits vergebener Adresse behalten
            // ihren alten Benutzernamen, bis die Verwaltung eine E-Mail-Adresse einträgt.
            $pdo->exec("UPDATE nutzer SET email = lower(trim(email)) WHERE email <> ''");
            $taken = $pdo->prepare('SELECT 1 FROM nutzer WHERE benutzername = ? AND id <> ?');
            $rename = $pdo->prepare('UPDATE nutzer SET benutzername = ? WHERE id = ?');
            foreach ($pdo->query("SELECT id, email FROM nutzer WHERE email <> '' AND benutzername <> email ORDER BY id")->fetchAll() as $row) {
                $taken->execute([$row['email'], $row['id']]);
                if (!$taken->fetchColumn()) {
                    $rename->execute([$row['email'], $row['id']]);
                }
            }
            $pdo->exec('PRAGMA user_version = 4');
        }
    }

    /**
     * Version 5: deutsches Schema → englisches Schema. Benennt Tabellen, Spalten und Indizes um
     * und übersetzt gespeicherte Werte (Status, Feldtypen, Einstellungen, Vorlagen).
     */
    private static function migrateToEnglish(PDO $pdo): void
    {
        $tables = [
            'einstellungen' => ['settings', ['schluessel' => 'name', 'wert' => 'value']],
            'nutzer' => ['users', ['benutzername' => 'username', 'passwort_hash' => 'password_hash', 'passwort_aendern' => 'must_change_password',
                'aktiv' => 'active', 'caldav_benutzer' => 'caldav_user', 'caldav_passwort' => 'caldav_password', 'erstellt' => 'created',
                'letzte_anmeldung' => 'last_login']],
            'vorlagen' => ['templates', ['daten' => 'data', 'erstellt' => 'created']],
            'aktionen' => ['event_types', ['titel' => 'title', 'einleitung' => 'intro', 'ort' => 'location', 'dauer' => 'duration',
                'raster' => 'interval', 'puffer' => 'buffer', 'vorlauf' => 'lead_time', 'plaetze' => 'seats', 'storno_bis' => 'cancel_hours',
                'kalender_url' => 'calendar_url', 'konflikt_urls' => 'conflict_urls', 'benachrichtigung' => 'notification',
                'bestaetigung' => 'confirmation', 'aktiv' => 'active', 'erstellt' => 'created', 'nutzer_id' => 'user_id', 'vorlage_id' => 'template_id']],
            'zeitfenster' => ['time_windows', ['aktion_id' => 'event_type_id', 'datum_von' => 'date_from', 'datum_bis' => 'date_to',
                'zeit_von' => 'time_from', 'zeit_bis' => 'time_to', 'wochentage' => 'weekdays']],
            'felder' => ['fields', ['aktion_id' => 'event_type_id', 'sortierung' => 'sort_order', 'schritt' => 'step', 'typ' => 'type',
                'bezeichnung' => 'label', 'optionen' => 'options', 'pflicht' => 'required', 'hinweis' => 'note']],
            'buchungen' => ['bookings', ['aktion_id' => 'event_type_id', 'beginn' => 'start', 'ende' => 'end', 'angaben' => 'answers',
                'kalender_status' => 'calendar_status', 'erstellt' => 'created', 'storniert' => 'cancelled']],
            'drossel' => ['throttle', ['art' => 'kind', 'zeit' => 'time']],
        ];
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach (['buchungen_zeit', 'drossel_idx', 'aktionen_nutzer'] as $index) {
                $pdo->exec("DROP INDEX IF EXISTS $index");
            }
            foreach ($tables as $old => [$new, $columns]) {
                $pdo->exec("ALTER TABLE $old RENAME TO $new");
                foreach ($columns as $from => $to) {
                    $pdo->exec("ALTER TABLE $new RENAME COLUMN $from TO $to");
                }
            }
            $pdo->exec(<<<'SQL'
                CREATE INDEX IF NOT EXISTS event_types_user ON event_types (user_id);
                CREATE INDEX IF NOT EXISTS bookings_time ON bookings (event_type_id, status, start);
                CREATE INDEX IF NOT EXISTS throttle_idx ON throttle (kind, ip, time);
                DELETE FROM throttle;
                UPDATE bookings SET status = 'confirmed' WHERE status = 'bestaetigt';
                UPDATE bookings SET status = 'cancelled' WHERE status = 'storniert';
                UPDATE bookings SET calendar_status = 'off' WHERE calendar_status = 'aus';
                UPDATE bookings SET calendar_status = 'removed' WHERE calendar_status = 'entfernt';
                UPDATE bookings SET calendar_status = 'remove_error: ' || substr(calendar_status, 24) WHERE calendar_status LIKE 'fehler beim Entfernen: %';
                UPDATE bookings SET calendar_status = 'error: ' || substr(calendar_status, 9) WHERE calendar_status LIKE 'fehler: %';
                UPDATE fields SET step = 'questions' WHERE step = 'fragen';
                UPDATE fields SET step = 'data' WHERE step = 'daten';
                SQL);
            $types = ['zahl' => 'number', 'datum' => 'date', 'auswahl' => 'select', 'optionen' => 'options', 'mehrfach' => 'multiple', 'hinweis' => 'note'];
            $st = $pdo->prepare('UPDATE fields SET type = ? WHERE type = ?');
            foreach ($types as $old => $new) {
                $st->execute([$new, $old]);
            }
            $settings = ['firma' => 'company', 'farbe' => 'color', 'kontakt_hinweis' => 'contact_note', 'fusszeile' => 'footer',
                'impressum_url' => 'imprint_url', 'datenschutz_url' => 'privacy_url', 'uebersicht' => 'overview', 'einbetten_erlaubt' => 'embed_allowed'];
            $st = $pdo->prepare('UPDATE settings SET name = ? WHERE name = ?');
            foreach ($settings as $old => $new) {
                $st->execute([$new, $old]);
            }
            // Vorlagen: Schlüssel im JSON und die Werte des Kopfstils
            $keys = ['beschreibung' => 'description', 'akzent' => 'accent', 'akzent2' => 'accent2', 'ueberschrift' => 'heading',
                'grund' => 'background', 'flaeche' => 'surface', 'kopf_stil' => 'header_style', 'kopf_grund' => 'header_background',
                'kopf_text' => 'header_text', 'schrift' => 'font', 'knopf_versal' => 'button_uppercase', 'zierleiste' => 'decor_bar', 'firma' => 'company'];
            $st = $pdo->prepare('UPDATE templates SET data = ? WHERE id = ?');
            foreach ($pdo->query('SELECT id, data FROM templates')->fetchAll() as $row) {
                $data = json_decode((string) $row['data'], true);
                if (!is_array($data)) {
                    continue;
                }
                $new = [];
                foreach ($data as $k => $w) {
                    $new[$keys[$k] ?? $k] = $w;
                }
                if (isset($new['header_style'])) {
                    $new['header_style'] = ['schlicht' => 'plain', 'balken' => 'bar'][$new['header_style']] ?? $new['header_style'];
                }
                $st->execute([json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $row['id']]);
            }
            $pdo->exec('PRAGMA user_version = 5');
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public static function all(string $sql, array $p = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $p = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $value = $st->fetchColumn();
        return $value === false ? null : $value;
    }

    public static function execute(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public static function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')';
        self::execute($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, int $id, array $data): void
    {
        $set = implode(', ', array_map(fn ($s) => "$s = ?", array_keys($data)));
        self::execute("UPDATE $table SET $set WHERE id = ?", [...array_values($data), $id]);
    }
}
