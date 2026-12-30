<?php
declare(strict_types=1);

// Unit-Tests ohne Abhängigkeiten (keine Datenbank, kein Netz). Aufruf: php tests/run.php

$testConfig = tempnam(sys_get_temp_dir(), 'pb');
file_put_contents($testConfig, "<?php return ['secret_key' => 'test-secret', 'data_dir' => '/nonexistent'];");
putenv('PB_CONFIG=' . $testConfig);
register_shutdown_function(fn () => @unlink($testConfig));
require __DIR__ . '/../src/bootstrap.php';

$errors = 0;
$count = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $errors, $count;
    $count++;
    if ($actual !== $expected) {
        $errors++;
        echo "✗ $name\n  erwartet: " . var_export($expected, true) . "\n  erhalten: " . var_export($actual, true) . "\n";
    }
}

$tz = new DateTimeZone('Europe/Berlin');
$ts = fn (string $s) => (new DateTimeImmutable($s, $tz))->getTimestamp();
$eventType = ['duration' => 45, 'interval' => 45, 'buffer' => 0, 'lead_time' => 0, 'seats' => 1];
$window = [['date_from' => '2027-01-17', 'date_to' => '2027-01-19', 'time_from' => '08:00', 'time_to' => '17:00', 'weekdays' => '1234567']];
$early = $ts('2027-01-01 00:00');

// --- Slots
$s = Slots::calculate($eventType, $window, [], [], $early, $tz);
check('3 Tage × 12 Termine à 45 Min. zwischen 8 und 17 Uhr', count($s), 36);
check('erster Termin 17.01. 08:00', array_key_first($s), $ts('2027-01-17 08:00'));
check('letzter Termin 19.01. 16:15', array_key_last($s), $ts('2027-01-19 16:15'));
check('Ende = Beginn + 45 Min.', $s[$ts('2027-01-17 08:00')]['end'], $ts('2027-01-17 08:45'));

$onlyWeekdays = [array_replace($window[0], ['weekdays' => '12345'])];
check('17.01.2027 ist Sonntag → nur 18./19.', count(Slots::calculate($eventType, $onlyWeekdays, [], [], $early, $tz)), 24);

$busy = [[$ts('2027-01-17 10:00'), $ts('2027-01-17 11:00')]];
$s = Slots::calculate($eventType, $window, $busy, [], $early, $tz);
check('Kalendertermin 10–11 Uhr blockiert 09:30 und 10:15', count($s), 34);
check('11:00 bleibt frei (grenzt nur an)', isset($s[$ts('2027-01-17 11:00')]), true);

$s = Slots::calculate(array_replace($eventType, ['buffer' => 15]), $window, $busy, [], $early, $tz);
check('mit 15 Min. Puffer fällt auch 11:00 weg', isset($s[$ts('2027-01-17 11:00')]), false);
check('mit Puffer bleibt 08:45 frei', isset($s[$ts('2027-01-17 08:45')]), true);

$s = Slots::calculate(array_replace($eventType, ['lead_time' => 12]), $window, [], [], $ts('2027-01-17 07:00'), $tz);
check('12 Std. Vorlauf: erster freier Termin am Folgetag', array_key_first($s), $ts('2027-01-18 08:00'));

$booked = [[$ts('2027-01-17 08:00'), $ts('2027-01-17 08:45')]];
$s = Slots::calculate(array_replace($eventType, ['seats' => 2]), $window, [], $booked, $early, $tz);
check('2 Plätze, 1 gebucht → 1 frei', $s[$ts('2027-01-17 08:00')]['free'], 1);
$s = Slots::calculate(array_replace($eventType, ['seats' => 2]), $window, [], [...$booked, ...$booked], $early, $tz);
check('2 Plätze, 2 gebucht → ausgebucht', isset($s[$ts('2027-01-17 08:00')]), false);

$s = Slots::calculate(array_replace($eventType, ['interval' => 30]), [array_replace($window[0], ['date_to' => '2027-01-17'])], [], [], $early, $tz);
check('Taktung 30 Min. bei 45 Min. Dauer', count($s), 17);

$summer = [['date_from' => '2027-03-28', 'date_to' => '2027-03-28', 'time_from' => '08:00', 'time_to' => '09:00', 'weekdays' => '1234567']];
$s = Slots::calculate(array_replace($eventType, ['duration' => 60, 'interval' => 60]), $summer, [], [], $early, $tz);
check('Zeitumstellung: 08:00 Sommerzeit = 06:00 UTC', gmdate('H:i', (int) array_key_first($s)), '06:00');

check('Zeitraum für Kalenderabfrage', Slots::period($window, $tz), [$ts('2027-01-17 08:00'), $ts('2027-01-19 17:00')]);
check('Uhrzeit 8:05', Slots::timeOfDay('8:05'), [8, 5]);
check('Uhrzeit ungültig', Slots::timeOfDay('25:00'), null);

// --- iCalendar lesen
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
    . "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=\"Europe/Berlin\":20270117T100000\r\nDTEND;TZID=Europe/Berlin:20270117T110000\r\nSUMMARY:Besprechung\\, intern\r\n"
    . "BEGIN:VALARM\r\nTRIGGER:-PT15M\r\nACTION:DISPLAY\r\nEND:VALARM\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:b\r\nDTSTART:20270117T130000Z\r\nDURATION:PT1H30M\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:c\r\nDTSTART;VALUE=DATE:20270118\r\nDTEND;VALUE=DATE:20270119\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:d\r\nDTSTART;TZID=W. Europe Standard Time:20270119T090000\r\nDTEND;TZID=W. Europe Standard Time:20270119T093000\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:e-mit-sehr-langer-\r\n kennung\r\nDTSTART:20270120T080000\r\nEND:VEVENT\r\n"
    . "END:VCALENDAR\r\n";
$t = Ical::appointments($ics, $tz);
check('5 Termine gelesen', count($t), 5);
check('TZID in Anführungszeichen', $t[0]['start'], $ts('2027-01-17 10:00'));
check('Text entschlüsselt', $t[0]['title'], 'Besprechung, intern');
check('UTC + DURATION', $t[1]['end'] - $t[1]['start'], 5400);
check('TRANSPARENT erkannt', $t[1]['transparent'], true);
check('Ganztägig: Beginn lokal 00:00', $t[2]['start'], $ts('2027-01-18 00:00'));
check('Ganztägig: Ende Folgetag', $t[2]['end'], $ts('2027-01-19 00:00'));
check('Windows-Zeitzone', $t[3]['start'], $ts('2027-01-19 09:00'));
check('CANCELLED erkannt', $t[3]['cancelled'], true);
check('gefaltete Zeile', $t[4]['uid'], 'e-mit-sehr-langer-kennung');
check('Ohne Zeitzone = lokale Zeit', $t[4]['start'], $ts('2027-01-20 08:00'));
check('Dauer P1W', Ical::duration('P1W'), 604800);

// --- iCalendar schreiben
$from = Ical::calendar(['uid' => 'tb-1-x@terminbuchung', 'start' => $ts('2027-01-17 08:00'), 'end' => $ts('2027-01-17 08:45'),
    'title' => 'Mietergespräch: Müller, Hans', 'description' => str_repeat('Äöü ', 40) . "\nZeile 2; Ende", 'location' => 'Rodauer Weg 29']);
$rowsOk = true;
foreach (explode("\r\n", $from) as $row) {
    $rowsOk = $rowsOk && strlen($row) <= 75;
}
check('alle Zeilen ≤ 75 Oktette', $rowsOk, true);
check('UTF-8 nicht zerteilt', mb_check_encoding(str_replace("\r\n ", '', $from), 'UTF-8'), true);
$back = Ical::appointments($from, $tz)[0];
check('Rundreise Beginn', $back['start'], $ts('2027-01-17 08:00'));
check('Rundreise Titel mit Komma', $back['title'], 'Mietergespräch: Müller, Hans');
check('Endet mit CRLF', str_ends_with($from, "END:VCALENDAR\r\n"), true);

// --- Felder
$select = ['id' => 1, 'type' => 'select', 'required' => 1, 'options' => "Erstgespräch\nFolgetermin", 'label' => 'Art', 'note' => ''];
check('Pflichtfeld leer', Fields::validate($select, ''), 'Bitte treffen Sie eine Auswahl.');
check('Auswahl gültig', Fields::validate($select, 'Folgetermin'), null);
check('Auswahl ungültig', Fields::validate($select, 'Hack'), 'Bitte eine der Möglichkeiten wählen.');
$more = ['id' => 2, 'type' => 'multiple', 'required' => 0, 'options' => "A\nB", 'label' => 'M', 'note' => ''];
check('Mehrfach filtert Unbekanntes', Fields::value($more, ['A', 'X', 'B']), ['A', 'B']);
$mail = ['id' => 3, 'type' => 'email', 'required' => 0, 'options' => '', 'label' => 'E', 'note' => ''];
check('E-Mail optional leer ok', Fields::validate($mail, ''), null);
check('E-Mail ungültig', Fields::validate($mail, 'kein-at'), 'Bitte eine gültige E-Mail-Adresse angeben.');
check('Text wird gekürzt/normalisiert', Fields::value(['type' => 'text'], "  a \n  b "), 'a b');
check('HTML wird escaped', str_contains(Fields::html(['id' => 4, 'type' => 'text', 'required' => 0, 'options' => '', 'label' => '<b>', 'note' => ''], '"><script>', null), '<script>'), false);
check('Angaben ohne leere optionale Felder', Fields::answers([$select, $mail], [1 => 'Folgetermin', 3 => '']), [['Art', 'Folgetermin']]);

// --- Nutzer: Verschlüsselung und Passwörter
$secret = User::encrypt('app-passwort-ÄÖÜ-123');
check('Verschlüsselt mit Versionspräfix', str_starts_with($secret, 'v1:'), true);
check('Klartext nicht enthalten', str_contains($secret, 'app-passwort'), false);
check('Entschlüsseln liefert Original', User::decrypt($secret), 'app-passwort-ÄÖÜ-123');
check('Zufälliger IV: zwei Verschlüsselungen verschieden', User::encrypt('x') !== User::encrypt('x'), true);
$tampered = substr($secret, 0, -2) . (substr($secret, -2, 1) === 'A' ? 'B' : 'A') . substr($secret, -1);
try {
    User::decrypt($tampered);
    $detected = false;
} catch (RuntimeException) {
    $detected = true;
}
check('Manipulation wird erkannt (GCM)', $detected, true);
check('Leerer Wert bleibt leer', User::decrypt(''), '');
check('Passwort zu kurz', User::passwordErrors('short') !== null, true);
check('Passwort ok', User::passwordErrors('lang-genug-123'), null);
check('Zufallspasswort 14 Zeichen', strlen(User::randomPassword()), 14);

// --- Design-Vorlagen
[$v, $f] = Templates::normalize(['name' => ' Test ', 'accent' => '#ABCDEF', 'accent2' => 'red', 'radius' => '99', 'font' => 'comic', 'header_style' => 'bar', 'decor_bar' => '1']);
check('Vorlage: keine Fehler', $f, []);
check('Vorlage: Name getrimmt', $v['name'], 'Test');
check('Vorlage: Farbe klein geschrieben', $v['accent'], '#abcdef');
check('Vorlage: ungültige Farbe → Standard', $v['accent2'], Templates::DEFAULTS['accent2']);
check('Vorlage: Rundung begrenzt', $v['radius'], 24);
check('Vorlage: unbekannte Schrift → system', $v['font'], 'system');
[, $f] = Templates::normalize(['name' => '', 'logo_url' => 'javascript:alert(1)']);
check('Vorlage: Name und Logo-Adresse werden bemängelt', count($f), 2);
[$v] = Templates::normalize(['name' => 'x', 'css' => '.a{color:red}</style><script>alert(1)</script>']);
check('Vorlage: eigenes CSS kann <style> nicht verlassen', str_contains(Templates::css($v), '<'), false);
$row = Templates::toRow(Templates::bundled()[0]);
$back = Templates::fromRow(['id' => 7, 'name' => $row['name'], 'data' => $row['data']]);
check('Vorlage: Speichern und Laden verlustfrei', array_diff_key($back, ['id' => 1]), Templates::bundled()[0]);
$css = Templates::css($back);
check('Vorlage Modern: Königsblau', str_contains($css, '--accent:#0601a5'), true);
check('Vorlage Modern: Montserrat eingebunden', str_contains($css, 'fonts/Montserrat-600.woff'), true);
check('Vorlage Modern: Balken und Zierleiste', str_contains($css, 'clip-path') && str_contains($css, 'h1::after'), true);
foreach (Templates::bundled() as $m) {
    check('Mitgelieferte Vorlage gültig: ' . $m['name'], Templates::normalize($m), [$m, []]);
}
foreach (['Montserrat-500.woff', 'Montserrat-600.woff', 'OpenSans-400.woff', 'OpenSans-600.woff', 'HankenGrotesk.woff2'] as $font) {
    check("Schriftdatei $font vorhanden", is_file(__DIR__ . "/../public/assets/fonts/$font"), true);
}
$sober = Templates::css(Templates::bundled()[1]);
check('Vorlage Sachlich: Navy-Blau und Hanken Grotesk', str_contains($sober, '--accent:#1c3b8e') && str_contains($sober, 'fonts/HankenGrotesk.woff2'), true);
check('Vorlage Sachlich: fette Überschriften', str_contains($sober, 'h1,h2{font-weight:700}'), true);

// --- Terminauswahl (Kalender + Uhrzeiten)
$ts = fn (string $d) => (new DateTimeImmutable($d, tz()))->getTimestamp();
$free = [['start' => $ts('2026-12-07 08:00'), 'free' => 1], ['start' => $ts('2026-12-07 13:45'), 'free' => 2],
    ['start' => $ts('2026-12-08 09:00'), 'free' => 1], ['start' => $ts('2027-01-12 10:00'), 'free' => 1]];
$visible = function (string $h, string $kind): array {
    preg_match_all('/data-' . $kind . '="([^"]+)"(?! hidden)>/', $h, $m);
    return $m[1];
};
$h = slot_picker_html($free);
check('Terminwahl: ein Monat sichtbar (erster freier Monat)', $visible($h, 'month'), ['2026-12']);
check('Terminwahl: Monate von Dezember bis Januar', substr_count($h, 'class="month"'), 2);
check('Terminwahl: erster freier Tag gewählt', $visible($h, 'day'), ['2026-12-07']);
check('Terminwahl: freie Tage als Knöpfe', substr_count($h, 'name="day"'), 3);
check('Terminwahl: Uhrzeiten aller Tage enthalten', substr_count($h, 'name="slot"'), 4);
check('Terminwahl: Dezember 2026 beginnt dienstags', str_contains($h, '<tbody><tr><td></td><td><span class="day-empty">1</span>'), true);
check('Terminwahl: Monatsnavigation vor', str_contains($h, 'name="month" value="2027-01" class="month-nav next"'), true);
$h = slot_picker_html($free, 0, '2026-12-08');
check('Terminwahl: Tag aus Formular', $visible($h, 'day'), ['2026-12-08']);
$h = slot_picker_html($free, 0, '', '2027-01');
check('Terminwahl: Monat aus Formular wählt dessen ersten freien Tag', [$visible($h, 'month'), $visible($h, 'day')], [['2027-01'], ['2027-01-12']]);
$h = slot_picker_html($free, $ts('2026-12-08 09:00'));
check('Terminwahl: Tag des gewählten Termins', $visible($h, 'day'), ['2026-12-08']);
check('Terminwahl: gewählter Termin markiert', substr_count($h, 'class="slot active"'), 1);
$h = slot_picker_html($free, 0, '1999-01-01', 'garbage');
check('Terminwahl: ungültige Eingaben → erster freier Tag', [$visible($h, 'month'), $visible($h, 'day')], [['2026-12'], ['2026-12-07']]);
check('Terminwahl: Plätze nur bei mehreren', [str_contains(slot_picker_html($free, 0, '', '', true), '2 frei'), str_contains(slot_picker_html($free), ' frei</small>')], [true, false]);
check('Terminwahl: ohne freie Termine leer', slot_picker_html([]), '');

// --- Benachrichtigung an den Mitarbeiter
check('Benachrichtigung: Mitarbeiter immer dabei', Booking::notificationRecipients(['notification' => ''], 'anna@example.de'), ['anna@example.de']);
check('Benachrichtigung: weitere Empfänger, Doppelte nur einmal', Booking::notificationRecipients(['notification' => 'Anna@Example.de, buero@example.de; kaputt'], 'anna@example.de'), ['anna@example.de', 'buero@example.de']);
check('Benachrichtigung: ohne Mitarbeiter-Adresse nur das Feld', Booking::notificationRecipients(['notification' => 'buero@example.de'], ''), ['buero@example.de']);

// --- Anmeldung per E-Mail-Adresse
check('Anmeldename = E-Mail klein und getrimmt', User::loginName('  Anna.Berger@Example.DE '), 'anna.berger@example.de');

// --- config.php im Docker-Image (Werte aus Umgebungsvariablen)
$envOld = getenv();
foreach (['PB_ADMIN_PASSWORD_HASH' => '$2y$10$abc/def', 'PB_MAIL_TEST_MODE' => 'false', 'PB_SMTP_PORT' => '465',
    'PB_EMBED_ALLOWED' => 'https://a.example, https://b.example', 'PB_BASE_URL' => 'https://termine.example/'] as $k => $value) {
    putenv("$k=$value");
}
putenv('PB_SECRET_KEY');
$dc = require __DIR__ . '/../deploy/config.env.php';
check('Docker-Config: Hash mit $ unverändert', $dc['admin']['password_hash'], '$2y$10$abc/def');
check('Docker-Config: Testmodus aus', $dc['mail']['test_mode'], false);
check('Docker-Config: Port als Zahl', $dc['mail']['smtp_port'], 465);
check('Docker-Config: Einbetten als Liste', $dc['embed_allowed'], ['https://a.example', 'https://b.example']);
check('Docker-Config: base_url ohne / am Ende', $dc['base_url'], 'https://termine.example');
check('Docker-Config: fehlender Wert = Standard', [$dc['secret_key'], $dc['admin']['user']], ['', 'admin']);
putenv('PB_MAIL_TEST_MODE');
check('Docker-Config: Testmodus ohne Angabe an', (require __DIR__ . '/../deploy/config.env.php')['mail']['test_mode'], true);
foreach (['PB_ADMIN_PASSWORD_HASH', 'PB_SMTP_PORT', 'PB_EMBED_ALLOWED', 'PB_BASE_URL'] as $k) {
    putenv($k);
}

// --- Einbetten erlaubt (CSP frame-ancestors)
check('Einbetten: Pfad wird abgeschnitten, Host klein', parse_embed_origins("https://Cloud.Example.de/apps/external/1\nhttps://cloud.example.de/"), [['https://cloud.example.de'], []]);
check('Einbetten: Port, Subdomain-Platzhalter, http', parse_embed_origins('https://nc.example.de:8443, *.x https://*.example.org http://intern.example'),
    [['https://nc.example.de:8443', 'https://*.example.org', 'http://intern.example'], ['*.x']]);
check('Einbetten: nichts Fremdes in den Header', parse_embed_origins(["https://a.example;script-src *", "'unsafe-inline'", 'javascript:alert(1)', "https://a.example\r\nX-Kopf: 1"])[0], []);
check('Einbetten: leer bleibt leer', parse_embed_origins(" \n ,"), [[], []]);

// --- Migration auf Version 5 (englisches Schema) aus einer Datenbank von PlanBar 1 (Version 3, deutsches Schema)
if (!extension_loaded('pdo_sqlite')) {
    echo "(Migrationstest übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    $openDb = function (string $dir): array {
        file_put_contents("$dir/config.php", '<?php return ' . var_export(['secret_key' => 'x', 'data_dir' => $dir], true) . ';');
        $command = 'PB_CONFIG=' . escapeshellarg("$dir/config.php") . ' ' . escapeshellarg(PHP_BINARY) . ' -r '
            . escapeshellarg('require ' . var_export(__DIR__ . '/../src/bootstrap.php', true) . '; Db::pdo();') . ' 2>&1';
        $output = [];
        exec($command, $output, $rc);
        return [$rc, implode("\n", $output)];
    };
    $removeDir = function (string $dir): void {
        array_map('unlink', glob("$dir/{,.}[!.]*", GLOB_BRACE));
        rmdir($dir);
    };

    $tmp = sys_get_temp_dir() . '/pb-mig-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    $old = new PDO("sqlite:$tmp/termine.sqlite");
    $old->exec(<<<'SQL'
        CREATE TABLE einstellungen (schluessel TEXT PRIMARY KEY, wert TEXT NOT NULL DEFAULT '');
        CREATE TABLE aktionen (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, titel TEXT NOT NULL, einleitung TEXT NOT NULL DEFAULT '',
            ort TEXT NOT NULL DEFAULT '', dauer INTEGER NOT NULL DEFAULT 30, raster INTEGER NOT NULL DEFAULT 30, puffer INTEGER NOT NULL DEFAULT 0,
            vorlauf INTEGER NOT NULL DEFAULT 12, plaetze INTEGER NOT NULL DEFAULT 1, storno_bis INTEGER NOT NULL DEFAULT 24,
            kalender_url TEXT NOT NULL DEFAULT '', konflikt_urls TEXT NOT NULL DEFAULT '', benachrichtigung TEXT NOT NULL DEFAULT '',
            bestaetigung TEXT NOT NULL DEFAULT '', aktiv INTEGER NOT NULL DEFAULT 1, erstellt INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE zeitfenster (id INTEGER PRIMARY KEY, aktion_id INTEGER NOT NULL REFERENCES aktionen(id) ON DELETE CASCADE,
            datum_von TEXT NOT NULL, datum_bis TEXT NOT NULL, zeit_von TEXT NOT NULL, zeit_bis TEXT NOT NULL, wochentage TEXT NOT NULL DEFAULT '1234567');
        CREATE TABLE felder (id INTEGER PRIMARY KEY, aktion_id INTEGER NOT NULL REFERENCES aktionen(id) ON DELETE CASCADE,
            sortierung INTEGER NOT NULL DEFAULT 0, schritt TEXT NOT NULL DEFAULT 'daten', typ TEXT NOT NULL DEFAULT 'text', bezeichnung TEXT NOT NULL,
            optionen TEXT NOT NULL DEFAULT '', pflicht INTEGER NOT NULL DEFAULT 0, hinweis TEXT NOT NULL DEFAULT '');
        CREATE TABLE buchungen (id INTEGER PRIMARY KEY, aktion_id INTEGER NOT NULL REFERENCES aktionen(id), beginn INTEGER NOT NULL,
            ende INTEGER NOT NULL, name TEXT NOT NULL, email TEXT NOT NULL, angaben TEXT NOT NULL DEFAULT '[]', uid TEXT NOT NULL UNIQUE,
            token TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'bestaetigt', kalender_status TEXT NOT NULL DEFAULT '',
            erstellt INTEGER NOT NULL, storniert INTEGER);
        CREATE INDEX buchungen_zeit ON buchungen (aktion_id, status, beginn);
        CREATE TABLE drossel (art TEXT NOT NULL, ip TEXT NOT NULL, zeit INTEGER NOT NULL);
        CREATE INDEX drossel_idx ON drossel (art, ip, zeit);
        CREATE TABLE nutzer (id INTEGER PRIMARY KEY, benutzername TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, email TEXT NOT NULL DEFAULT '',
            passwort_hash TEXT NOT NULL DEFAULT '', passwort_aendern INTEGER NOT NULL DEFAULT 1, aktiv INTEGER NOT NULL DEFAULT 1,
            caldav_benutzer TEXT NOT NULL DEFAULT '', caldav_passwort TEXT NOT NULL DEFAULT '', erstellt INTEGER NOT NULL DEFAULT 0, letzte_anmeldung INTEGER);
        ALTER TABLE aktionen ADD COLUMN nutzer_id INTEGER REFERENCES nutzer(id);
        CREATE INDEX aktionen_nutzer ON aktionen (nutzer_id);
        CREATE TABLE vorlagen (id INTEGER PRIMARY KEY, name TEXT NOT NULL, daten TEXT NOT NULL DEFAULT '{}', erstellt INTEGER NOT NULL DEFAULT 0);
        ALTER TABLE aktionen ADD COLUMN vorlage_id INTEGER REFERENCES vorlagen(id) ON DELETE SET NULL;
        INSERT INTO nutzer (id, benutzername, name, email) VALUES (1, 'aberger', 'Anna', ' Anna@Example.de'), (2, 'ohne', 'Otto', ''),
            (3, 'doppelt', 'Dora', 'anna@example.de'), (4, 'bmeier', 'Bernd', 'bernd@example.de');
        INSERT INTO vorlagen (id, name, daten) VALUES (1, 'Haus', '{"akzent":"#112233","kopf_stil":"balken","knopf_versal":1,"css":".karte{color:red}"}');
        INSERT INTO aktionen (id, slug, titel, raster, storno_bis, nutzer_id, vorlage_id) VALUES (1, 'demo', 'Demo', 45, 12, 1, 1);
        INSERT INTO zeitfenster (aktion_id, datum_von, datum_bis, zeit_von, zeit_bis) VALUES (1, '2027-01-04', '2027-01-08', '08:00', '17:00');
        INSERT INTO felder (aktion_id, schritt, typ, bezeichnung, optionen) VALUES (1, 'fragen', 'auswahl', 'Anliegen', "A\nB"), (1, 'daten', 'hinweis', 'Info', '');
        INSERT INTO buchungen (aktion_id, beginn, ende, name, email, uid, token, status, kalender_status, erstellt, storniert) VALUES
            (1, 100, 200, 'K1', 'k1@example.invalid', 'tb-1-a@terminbuchung', 't1', 'bestaetigt', 'fehler: HTTP 403', 1, NULL),
            (1, 300, 400, 'K2', 'k2@example.invalid', 'tb-1-b@terminbuchung', 't2', 'storniert', 'fehler beim Entfernen: HTTP 404', 1, 5),
            (1, 500, 600, 'K3', 'k3@example.invalid', 'tb-1-c@terminbuchung', 't3', 'bestaetigt', 'aus', 1, NULL);
        INSERT INTO einstellungen (schluessel, wert) VALUES ('firma', 'Beispiel GmbH'), ('einbetten_erlaubt', 'https://cloud.example');
        INSERT INTO drossel (art, ip, zeit) VALUES ('login', '127.0.0.1', 1);
        PRAGMA user_version = 3;
        SQL);
    $old = null;
    check('Migration: läuft ohne Fehler', $openDb($tmp), [0, '']);
    check('Migration: Datei heißt planbar.sqlite', [is_file("$tmp/planbar.sqlite"), is_file("$tmp/termine.sqlite")], [true, false]);
    $new = new PDO("sqlite:$tmp/planbar.sqlite");
    $col = fn (string $sql) => $new->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    check('Migration: Version', (int) $new->query('PRAGMA user_version')->fetchColumn(), 9);
    check('Migration: Tabellen', $col("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"),
        ['bookings', 'event_types', 'events', 'fields', 'payments', 'settings', 'sevdesk_contacts', 'stripe_events', 'templates', 'throttle', 'time_windows', 'users']);
    check('Migration: bestehende Aktionen sind Terminaktionen', $col('SELECT DISTINCT kind FROM event_types'), ['appointment']);
    check('Migration v4: Anmeldenamen (Doppelte und Konten ohne E-Mail behalten den alten)',
        $new->query('SELECT id, username FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),
        [1 => 'anna@example.de', 2 => 'ohne', 3 => 'doppelt', 4 => 'bernd@example.de']);
    check('Migration: Aktion', $new->query('SELECT slug, interval, cancel_hours, user_id, template_id FROM event_types')->fetch(PDO::FETCH_ASSOC),
        ['slug' => 'demo', 'interval' => 45, 'cancel_hours' => 12, 'user_id' => 1, 'template_id' => 1]);
    check('Migration: Felder (Typ und Schritt übersetzt)', $col("SELECT step || '/' || type FROM fields ORDER BY id"), ['questions/select', 'data/note']);
    check('Migration: Status der Buchungen', $col('SELECT status FROM bookings ORDER BY id'), ['confirmed', 'cancelled', 'confirmed']);
    check('Migration: Kalenderstatus', $col('SELECT calendar_status FROM bookings ORDER BY id'), ['error: HTTP 403', 'remove_error: HTTP 404', 'off']);
    check('Migration: Zeitstempel der Absage', $col('SELECT cancelled FROM bookings WHERE id = 2'), [5]);
    check('Migration: Einstellungen', $new->query('SELECT name, value FROM settings ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR),
        ['company' => 'Beispiel GmbH', 'embed_allowed' => 'https://cloud.example']);
    check('Migration: Vorlage (Schlüssel, Kopfstil und Klassen im eigenen CSS übersetzt)',
        json_decode((string) $new->query('SELECT data FROM templates')->fetchColumn(), true),
        ['accent' => '#112233', 'header_style' => 'bar', 'button_uppercase' => 1, 'css' => '.card{color:red}']);
    check('Migration: Drosselung geleert', (int) $new->query('SELECT COUNT(*) FROM throttle')->fetchColumn(), 0);
    check('Migration: Indizes', $col("SELECT name FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%' ORDER BY name"),
        ['bookings_time', 'event_types_user', 'events_start', 'payments_intent', 'payments_session', 'payments_status', 'throttle_idx']);
    $new = null;
    check('Migration: zweiter Start ändert nichts', $openDb($tmp), [0, '']);
    $removeDir($tmp);

    // Version 8: Kalender wandern ins Profil. Ausgangslage: Datenbank auf Version 7 (Spalten von 8 wieder entfernt)
    $tmp = sys_get_temp_dir() . '/pb-mig8-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    $openDb($tmp);
    $db = new PDO("sqlite:$tmp/planbar.sqlite");
    $db->exec(<<<'SQL'
        ALTER TABLE users DROP COLUMN calendar_url;
        ALTER TABLE users DROP COLUMN conflict_urls;
        ALTER TABLE event_types DROP COLUMN calendar_mode;
        ALTER TABLE bookings DROP COLUMN calendar_url;
        INSERT INTO users (id, username, name) VALUES (1, 'a@example.invalid', 'A'), (2, 'b@example.invalid', 'B'), (3, 'c@example.invalid', 'C');
        INSERT INTO event_types (id, slug, title, user_id, active, kind, calendar_url, conflict_urls) VALUES
            (3, 'abweichend', 'Y', 1, 1, 'appointment', 'https://k.example/y/', ''),
            (4, 'ohne', 'ohne', 1, 1, 'appointment', '', ''),
            (5, 'neueste-aktive', 'X', 1, 1, 'appointment', 'https://k.example/x/', 'https://k.example/privat/'),
            (6, 'inaktiv', 'X inaktiv', 1, 0, 'appointment', 'https://k.example/x/', 'https://k.example/privat/'),
            (7, 'nur-belegt', 'B', 2, 1, 'appointment', '', 'https://k.example/b/'),
            (8, 'veranstaltung', 'V', 1, 1, 'event', '', ''),
            (9, 'ohne-b', 'ohne B', 2, 1, 'appointment', '', '');
        INSERT INTO bookings (id, event_type_id, start, end, name, email, uid, token, calendar_status, created) VALUES
            (1, 5, 1, 2, 'K', 'k@example.invalid', 'u1', 't1', 'ok', 0),
            (2, 4, 1, 2, 'K', 'k@example.invalid', 'u2', 't2', 'off', 0);
        PRAGMA user_version = 7;
        SQL);
    $db = null;
    check('Migration v8: läuft ohne Fehler', $openDb($tmp), [0, '']);
    $db = new PDO("sqlite:$tmp/planbar.sqlite");
    check('Migration v8: Profil bekommt den Kalender der neuesten aktiven Aktion',
        $db->query('SELECT id, calendar_url, conflict_urls FROM users ORDER BY id')->fetchAll(PDO::FETCH_NUM),
        [[1, 'https://k.example/x/', 'https://k.example/privat/'], [2, '', ''], [3, '', '']]);
    check('Migration v8: Aktionen (gleich → Profil, abweichend → eigener, ohne → keiner)',
        $db->query('SELECT id, calendar_mode, calendar_url, conflict_urls FROM event_types ORDER BY id')->fetchAll(PDO::FETCH_NUM), [
            [3, 'own', 'https://k.example/y/', ''],
            [4, 'none', '', ''],
            [5, 'profile', '', ''],
            [6, 'profile', '', ''],
            [7, 'own', '', 'https://k.example/b/'],
            [8, 'none', '', ''],
            [9, 'profile', '', ''],
        ]);
    check('Migration v8: Buchungen merken sich ihren Kalender', $db->query('SELECT calendar_url FROM bookings ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
        ['https://k.example/x/', '']);
    $db = null;
    check('Migration v8: zweiter Start ändert nichts', $openDb($tmp), [0, '']);
    $removeDir($tmp);

    // Neue Installation: Schema Version 5 und die beiden Beispiel-Vorlagen
    $tmp = sys_get_temp_dir() . '/pb-neu-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    check('Neue Datenbank: läuft ohne Fehler', $openDb($tmp), [0, '']);
    $new = new PDO("sqlite:$tmp/planbar.sqlite");
    check('Neue Datenbank: Version und Vorlagen', [(int) $new->query('PRAGMA user_version')->fetchColumn(),
        (int) $new->query('SELECT COUNT(*) FROM templates')->fetchColumn()], [9, 2]);
    $new = null;
    $removeDir($tmp);
}

check('Vorlagen-CSS aus Version 8: Klassen, Variablen und Vorlagen-Klasse übersetzt', Db::renameLegacyCss(
    '.vorlage-3 .karte .knopf.primaer,.knopfgruppe>.knopf,.feld-hinweistext{color:var(--akzent2);border:1px solid var(--linie)} .karte-x{x:1}'),
    '.template-3 .card .btn.primary,.btn-group>.btn,.field-notice{color:var(--accent2);border:1px solid var(--line)} .karte-x{x:1}');

// --- Doppelbuchung: Buchungen anderer Aktionen derselben Person sperren die Zeit
if (!extension_loaded('pdo_sqlite')) {
    echo "(Test zur Doppelbuchung übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    // Ergebnis: Zahl der freien Termine der zweiten Aktion (36 ohne Sperre) bei einer Buchung in der ersten
    $freeSlots = function (array $settings, int $secondOwner = 1): string {
        $tmp = sys_get_temp_dir() . '/pb-slots-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        $settings += ['secret_key' => 'x', 'data_dir' => $tmp];
        file_put_contents("$tmp/config.php", '<?php return ' . var_export($settings, true) . ';');
        file_put_contents("$tmp/run.php", '<?php
            require ' . var_export(__DIR__ . '/../src/bootstrap.php', true) . ';
            foreach ([1, 2] as $n) {
                Db::insert("users", ["id" => $n, "username" => "u$n@example.invalid", "name" => "U$n", "created" => 0]);
            }
            foreach ([1 => 1, 2 => ' . $secondOwner . '] as $id => $owner) {
                Db::insert("event_types", ["id" => $id, "slug" => "a$id", "title" => "A$id", "duration" => 45, "interval" => 45, "lead_time" => 0, "user_id" => $owner]);
                Db::insert("time_windows", ["event_type_id" => $id, "date_from" => "2099-01-05", "date_to" => "2099-01-07", "time_from" => "08:00", "time_to" => "17:00", "weekdays" => "1234567"]);
            }
            $start = (new DateTimeImmutable("2099-01-05 08:00", tz()))->getTimestamp();
            Db::insert("bookings", ["event_type_id" => 1, "start" => $start, "end" => $start + 2700, "name" => "N", "email" => "n@example.invalid", "uid" => "u1", "token" => "t1", "created" => 0]);
            echo count(Booking::freeSlots(Booking::eventType(2)));
        ');
        $previous = getenv('PB_CONFIG');
        putenv("PB_CONFIG=$tmp/config.php");
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tmp/run.php") . ' 2>&1', $output);
        putenv("PB_CONFIG=$previous");
        array_map('unlink', glob("$tmp/{,.}[!.]*", GLOB_BRACE));
        rmdir($tmp);
        return implode("\n", $output);
    };
    check('Doppelbuchung: andere Aktion derselben Person ist gesperrt', $freeSlots([]), '35');
    check('Doppelbuchung: Aktion einer anderen Person bleibt frei', $freeSlots([], 2), '36');
    check('Doppelbuchung: Sperre lässt sich abschalten', $freeSlots(['block_other_event_types' => false]), '36');
}

// --- Host-Header: ohne feste Adresse nur vertraute Hosts
$preset = config()['trusted_hosts'];
check('Host: localhost mit und ohne Port', [is_trusted_host('localhost', $preset), is_trusted_host('LOCALHOST:8080', $preset), is_trusted_host('127.0.0.1', $preset), is_trusted_host('[::1]:8080', $preset)], [true, true, true, true]);
check('Host: fremde und leere Werte', [is_trusted_host('boese.example', $preset), is_trusted_host('localhost.boese.example', $preset), is_trusted_host('localhost@boese.example', $preset), is_trusted_host('', $preset)], [false, false, false, false]);
check('Host: eigene Liste ersetzt die Vorgabe', [is_trusted_host('Intern.Example:8096', ['intern.example']), is_trusted_host('localhost', ['intern.example'])], [true, false]);
check('Host: ungültige Einträge werden erkannt', invalid_trusted_hosts(['intern.example', '[::1]', 'https://a.example', 'a.example/pfad', 'a b', 'a.example:80']), ['https://a.example', 'a.example/pfad', 'a b', 'a.example:80']);
putenv('PB_TRUSTED_HOSTS=intern.example, 192.168.1.5');
putenv('PB_BLOCK_OTHER_EVENT_TYPES=false');
$fromEnv = require __DIR__ . '/../deploy/config.env.php';
putenv('PB_TRUSTED_HOSTS');
putenv('PB_BLOCK_OTHER_EVENT_TYPES');
check('Docker: Umgebungsvariablen kommen an', [$fromEnv['trusted_hosts'], $fromEnv['block_other_event_types']], [['intern.example', '192.168.1.5'], false]);
check('Docker: ohne PB_TRUSTED_HOSTS gilt die Vorgabe', array_key_exists('trusted_hosts', require __DIR__ . '/../deploy/config.env.php'), false);

// --- Veranstaltungen: reine Funktionen
check('Ablauf: Zeilen mit und ohne Uhrzeit', Event::agenda("18:45 Einlass\n19.00 Uhr – Begrüßung\n\nFragen"), [
    ['time' => '18:45', 'title' => 'Einlass'], ['time' => '19:00', 'title' => 'Begrüßung'], ['time' => '', 'title' => 'Fragen'],
]);
check('Referenten: Name | Rolle', Event::speakers("Anna Muster | Referentin\nBernd\n"), [['name' => 'Anna Muster', 'role' => 'Referentin'], ['name' => 'Bernd', 'role' => '']]);
check('Preis lesen', array_map([Event::class, 'centsFrom'], ['', '0', '25', '24,50', '24.5', '1.234,50 €', '1.234', 'abc', '1,234', '-5']),
    [0, 0, 2500, 2450, 2450, 123450, 123400, null, null, null]);
check('Preis anzeigen', [Event::priceText(0), Event::priceText(2500), Event::priceText(2450), Event::priceText(123450)], ['kostenfrei', '25 €', '24,50 €', '1.234,50 €']);
check('Preis in der Bearbeitung', [Event::priceInput(2500), Event::priceInput(2450)], ['25', '24,50']);
$ev = ['status' => 'published', 'start' => 2000, 'registration_deadline' => null, 'capacity' => 10, 'venue' => 'Saal', 'street' => '', 'postal_code' => '12345', 'city' => 'Ort'];
check('Anmeldung offen bis Beginn', [Event::registrationOpen($ev, 1999), Event::registrationOpen($ev, 2000)], [true, false]);
check('Anmeldeschluss vor Beginn', Event::registrationOpen(['registration_deadline' => 1500] + $ev, 1600), false);
check('Entwurf: keine Anmeldung', Event::registrationOpen(['status' => 'draft'] + $ev, 1000), false);
check('freie Plätze nie negativ', [Event::free($ev, 4), Event::free($ev, 12)], [6, 0]);
check('Ort als Text ohne leere Teile', Event::venueText($ev), 'Saal, 12345 Ort');

// --- Online-Absage: Fristen, „bis zum Vortag“ = bis 23:59 Uhr Ortszeit am Tag davor
$evStart = $ts('2027-03-10 19:00');
$booking = ['status' => 'confirmed', 'start' => $evStart];
$dayBefore = ['cancel_hours' => Booking::CANCEL_DAY_BEFORE];
check('Absage Vortag: Frist ist Mitternacht des Veranstaltungstags', Booking::cancelDeadline($booking, $dayBefore), $ts('2027-03-10 00:00'));
check('Absage Vortag: am Vortag 23:59 möglich, ab 00:00 nicht', [Booking::cancelPossible($booking, $dayBefore, $ts('2027-03-09 23:59')), Booking::cancelPossible($booking, $dayBefore, $ts('2027-03-10 00:00'))], [true, false]);
check('Absage 24 Std.: Frist', Booking::cancelDeadline($booking, ['cancel_hours' => 24]), $ts('2027-03-09 19:00'));
check('Absage nicht möglich: keine Frist', [Booking::cancelDeadline($booking, ['cancel_hours' => -1]), Booking::cancelPossible($booking, ['cancel_hours' => -1], 0)], [null, false]);
check('Absage: schon stornierte Buchung nie', Booking::cancelPossible(['status' => 'cancelled'] + $booking, ['cancel_hours' => 0], 0), false);
$dst = ['status' => 'confirmed', 'start' => $ts('2027-03-28 10:00')]; // Tag der Zeitumstellung
check('Absage Vortag: auch am Tag der Zeitumstellung Mitternacht', Booking::cancelDeadline($dst, $dayBefore), $ts('2027-03-28 00:00'));

// --- Online-Zahlung (ohne Datenbank)
$secret = 'whsec_' . str_repeat('s', 24);
$body = '{"id":"evt_1"}';
check('Stripe-Signatur: gültig', Stripe::verifySignature($body, Stripe::signatureHeader($body, $secret, 1000), $secret, 1100), true);
check('Stripe-Signatur: verändert, falsches Geheimnis, zu alt, leer', [
    Stripe::verifySignature($body . ' ', Stripe::signatureHeader($body, $secret, 1000), $secret, 1000),
    Stripe::verifySignature($body, Stripe::signatureHeader($body, 'whsec_anders', 1000), $secret, 1000),
    Stripe::verifySignature($body, Stripe::signatureHeader($body, $secret, 1000), $secret, 1000 + 301),
    Stripe::verifySignature($body, '', $secret, 1000),
], [false, false, false, false]);
check('Stripe-Signatur: mehrere v1, eine passt', Stripe::verifySignature($body, 't=1000,v1=abc,' . substr(Stripe::signatureHeader($body, $secret, 1000), 7), $secret, 1000), true);
check('Stripe-Schlüssel erkennen', [Stripe::looksValid('rk_live_' . str_repeat('A', 30)), Stripe::looksValid('pk_test_' . str_repeat('A', 30)), Stripe::isTestKey('sk_test_x'), Stripe::isRestrictedKey('rk_live_x')],
    [true, false, true, true]);
check('Schlüssel nur maskiert anzeigen', [Payments::mask('rk_live_51Ab1234'), Payments::mask('whsec_abcWXYZ')], ['rk_live_…1234', 'whsec_…WXYZ']);
check('Name für sevDesk teilen', [Sevdesk::splitName('Anna Maria Muster'), Sevdesk::splitName('Cher')], [['Anna Maria', 'Muster'], ['Cher', '']]);
check('Rechnungsanschrift: Pflichtfelder', array_keys(Payments::billingErrors(Payments::billingFrom([]))), ['street', 'postal_code', 'city']);
check('Rechnungsanschrift: Ausland, USt-IdNr.', [
    Payments::billingErrors(Payments::billingFrom(['street' => 'Gasse 1', 'postal_code' => '1010', 'city' => 'Wien', 'country' => 'Österreich', 'vat_id' => 'ATU12345678'])),
    array_keys(Payments::billingErrors(Payments::billingFrom(['street' => 'Weg 1', 'postal_code' => '1234', 'city' => 'Ort', 'vat_id' => 'kaputt']))),
], [[], ['postal_code', 'vat_id']]);
$inv = Sevdesk::invoicePayload(['contact' => '7', 'contact_person' => '2', 'payment_method' => '3', 'tax_rate' => 19, 'invoice_date' => $ts('2027-01-05 10:00'),
    'paid_at' => $ts('2027-01-05 09:59'), 'title' => 'Seminar', 'name' => 'Anna Muster', 'event_start' => $ts('2027-02-01 19:00'), 'event_end' => $ts('2027-02-01 21:00'),
    'persons' => 2, 'unit_cents' => 2500, 'company' => '', 'vat_id' => '', 'street' => 'Weg 1', 'postal_code' => '83607', 'city' => 'Holzkirchen', 'country' => 'Deutschland']);
check('Rechnung: Datum, Leistungsdatum, brutto, Steuer', [$inv['invoice']['invoiceDate'], $inv['invoice']['deliveryDate'], $inv['invoice']['showNet'], $inv['invoice']['taxRule']['id'], $inv['invoice']['invoiceType']],
    ['2027-01-05', '2027-01-05', '0', 1, 'RE']);
check('Rechnung: Position mit Veranstaltungstag', [$inv['invoicePosSave'][0]['name'], $inv['invoicePosSave'][0]['quantity'], $inv['invoicePosSave'][0]['price']], ['Teilnahme Seminar am 01.02.2027', 2, 25.0]);
check('Rechnung: Fußtext als HTML mit Zahldatum', str_contains($inv['invoice']['footText'], 'am 05.01.2027') && !str_contains($inv['invoice']['footText'], "\n"), true);
check('Aufträge: Reihenfolge Rechnung, dann Gutschrift', [
    Payments::nextStep(['status' => 'paid', 'invoice_step' => '', 'credit_step' => '']),
    Payments::nextStep(['status' => 'paid', 'invoice_step' => 'sent', 'credit_step' => '']),
    Payments::nextStep(['status' => 'paid', 'invoice_step' => 'done', 'credit_step' => '']),
    Payments::nextStep(['status' => 'refunded', 'invoice_step' => 'done', 'credit_step' => '']),
    Payments::nextStep(['status' => 'refunded', 'invoice_step' => 'contact', 'credit_step' => '']),
    Payments::nextStep(['status' => 'open', 'invoice_step' => '', 'credit_step' => '']),
], ['contact', 'book', null, 'credit', 'skip_invoice', null]);

if (!extension_loaded('pdo_sqlite')) {
    echo "(Zahlungs-Szenario übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/payments_db.php') . ' 2>&1', $payOutput, $payRc);
    check('Zahlungs-Szenario (tests/payments_db.php)', [$payRc, implode("\n", $payOutput)], [0, '']);
}

if (!extension_loaded('pdo_sqlite')) {
    echo "(Veranstaltungs-Szenario übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/events_db.php') . ' 2>&1', $eventOutput, $eventRc);
    check('Veranstaltungs-Szenario (tests/events_db.php)', [$eventRc, implode("\n", $eventOutput)], [0, '']);
}

if (!extension_loaded('pdo_sqlite')) {
    echo "(Kalender-Szenario übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/calendar_db.php') . ' 2>&1', $calOutput, $calRc);
    check('Kalender-Szenario (tests/calendar_db.php)', [$calRc, implode("\n", $calOutput)], [0, '']);
}

echo ($errors === 0 ? "✓ alle $count Prüfungen bestanden\n" : "$errors von $count Prüfungen fehlgeschlagen\n");
exit($errors === 0 ? 0 : 1);
