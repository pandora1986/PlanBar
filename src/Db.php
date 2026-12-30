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
            $z = Templates::toRow($v);
            $st->execute([$z['name'], $z['data'], time()]);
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
                    $z = Templates::toRow($v);
                    $st->execute([$z['name'], $z['data'], time()]);
                }
            }
            $pdo->exec('PRAGMA user_version = 3');
        }
        if ($version < 4) {
            // Anmeldename = E-Mail-Adresse. Konten ohne E-Mail oder mit bereits vergebener Adresse behalten
            // ihren alten Benutzernamen, bis die Verwaltung eine E-Mail-Adresse einträgt.
            $pdo->exec("UPDATE nutzer SET email = lower(trim(email)) WHERE email <> ''");
            $belegt = $pdo->prepare('SELECT 1 FROM nutzer WHERE benutzername = ? AND id <> ?');
            $setzen = $pdo->prepare('UPDATE nutzer SET benutzername = ? WHERE id = ?');
            foreach ($pdo->query("SELECT id, email FROM nutzer WHERE email <> '' AND benutzername <> email ORDER BY id")->fetchAll() as $z) {
                $belegt->execute([$z['email'], $z['id']]);
                if (!$belegt->fetchColumn()) {
                    $setzen->execute([$z['email'], $z['id']]);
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
        $tabellen = [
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
            foreach ($tabellen as $alt => [$neu, $spalten]) {
                $pdo->exec("ALTER TABLE $alt RENAME TO $neu");
                foreach ($spalten as $von => $nach) {
                    $pdo->exec("ALTER TABLE $neu RENAME COLUMN $von TO $nach");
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
            $typen = ['zahl' => 'number', 'datum' => 'date', 'auswahl' => 'select', 'optionen' => 'options', 'mehrfach' => 'multiple', 'hinweis' => 'note'];
            $st = $pdo->prepare('UPDATE fields SET type = ? WHERE type = ?');
            foreach ($typen as $alt => $neu) {
                $st->execute([$neu, $alt]);
            }
            $einstellungen = ['firma' => 'company', 'farbe' => 'color', 'kontakt_hinweis' => 'contact_note', 'fusszeile' => 'footer',
                'impressum_url' => 'imprint_url', 'datenschutz_url' => 'privacy_url', 'uebersicht' => 'overview', 'einbetten_erlaubt' => 'embed_allowed'];
            $st = $pdo->prepare('UPDATE settings SET name = ? WHERE name = ?');
            foreach ($einstellungen as $alt => $neu) {
                $st->execute([$neu, $alt]);
            }
            // Vorlagen: Schlüssel im JSON und die Werte des Kopfstils
            $schluessel = ['beschreibung' => 'description', 'akzent' => 'accent', 'akzent2' => 'accent2', 'ueberschrift' => 'heading',
                'grund' => 'background', 'flaeche' => 'surface', 'kopf_stil' => 'header_style', 'kopf_grund' => 'header_background',
                'kopf_text' => 'header_text', 'schrift' => 'font', 'knopf_versal' => 'button_uppercase', 'zierleiste' => 'decor_bar', 'firma' => 'company'];
            $st = $pdo->prepare('UPDATE templates SET data = ? WHERE id = ?');
            foreach ($pdo->query('SELECT id, data FROM templates')->fetchAll() as $z) {
                $daten = json_decode((string) $z['data'], true);
                if (!is_array($daten)) {
                    continue;
                }
                $neu = [];
                foreach ($daten as $k => $w) {
                    $neu[$schluessel[$k] ?? $k] = $w;
                }
                if (isset($neu['header_style'])) {
                    $neu['header_style'] = ['schlicht' => 'plain', 'balken' => 'bar'][$neu['header_style']] ?? $neu['header_style'];
                }
                $st->execute([json_encode($neu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $z['id']]);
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
        $z = $st->fetch();
        return $z === false ? null : $z;
    }

    public static function value(string $sql, array $p = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $w = $st->fetchColumn();
        return $w === false ? null : $w;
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
