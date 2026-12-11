<?php
declare(strict_types=1);

// Unit-Tests ohne Abhängigkeiten (keine Datenbank, kein Netz). Aufruf: php tests/run.php

$testConfig = tempnam(sys_get_temp_dir(), 'tb');
file_put_contents($testConfig, "<?php return ['schluessel' => 'test-schluessel', 'daten_dir' => '/nonexistent'];");
putenv('TB_CONFIG=' . $testConfig);
register_shutdown_function(fn () => @unlink($testConfig));
require __DIR__ . '/../src/bootstrap.php';

$fehler = 0;
$anzahl = 0;
function pruefe(string $name, mixed $ist, mixed $soll): void
{
    global $fehler, $anzahl;
    $anzahl++;
    if ($ist !== $soll) {
        $fehler++;
        echo "✗ $name\n  erwartet: " . var_export($soll, true) . "\n  erhalten: " . var_export($ist, true) . "\n";
    }
}

$tz = new DateTimeZone('Europe/Berlin');
$ts = fn (string $s) => (new DateTimeImmutable($s, $tz))->getTimestamp();
$aktion = ['dauer' => 45, 'raster' => 45, 'puffer' => 0, 'vorlauf' => 0, 'plaetze' => 1];
$fenster = [['datum_von' => '2027-01-17', 'datum_bis' => '2027-01-19', 'zeit_von' => '08:00', 'zeit_bis' => '17:00', 'wochentage' => '1234567']];
$frueh = $ts('2027-01-01 00:00');

// --- Slots
$s = Slots::berechnen($aktion, $fenster, [], [], $frueh, $tz);
pruefe('3 Tage × 12 Termine à 45 Min. zwischen 8 und 17 Uhr', count($s), 36);
pruefe('erster Termin 17.01. 08:00', array_key_first($s), $ts('2027-01-17 08:00'));
pruefe('letzter Termin 19.01. 16:15', array_key_last($s), $ts('2027-01-19 16:15'));
pruefe('Ende = Beginn + 45 Min.', $s[$ts('2027-01-17 08:00')]['ende'], $ts('2027-01-17 08:45'));

$nurWerktage = [array_replace($fenster[0], ['wochentage' => '12345'])];
pruefe('17.01.2027 ist Sonntag → nur 18./19.', count(Slots::berechnen($aktion, $nurWerktage, [], [], $frueh, $tz)), 24);

$belegt = [[$ts('2027-01-17 10:00'), $ts('2027-01-17 11:00')]];
$s = Slots::berechnen($aktion, $fenster, $belegt, [], $frueh, $tz);
pruefe('Kalendertermin 10–11 Uhr blockiert 09:30 und 10:15', count($s), 34);
pruefe('11:00 bleibt frei (grenzt nur an)', isset($s[$ts('2027-01-17 11:00')]), true);

$s = Slots::berechnen(array_replace($aktion, ['puffer' => 15]), $fenster, $belegt, [], $frueh, $tz);
pruefe('mit 15 Min. Puffer fällt auch 11:00 weg', isset($s[$ts('2027-01-17 11:00')]), false);
pruefe('mit Puffer bleibt 08:45 frei', isset($s[$ts('2027-01-17 08:45')]), true);

$s = Slots::berechnen(array_replace($aktion, ['vorlauf' => 12]), $fenster, [], [], $ts('2027-01-17 07:00'), $tz);
pruefe('12 Std. Vorlauf: erster freier Termin am Folgetag', array_key_first($s), $ts('2027-01-18 08:00'));

$gebucht = [[$ts('2027-01-17 08:00'), $ts('2027-01-17 08:45')]];
$s = Slots::berechnen(array_replace($aktion, ['plaetze' => 2]), $fenster, [], $gebucht, $frueh, $tz);
pruefe('2 Plätze, 1 gebucht → 1 frei', $s[$ts('2027-01-17 08:00')]['frei'], 1);
$s = Slots::berechnen(array_replace($aktion, ['plaetze' => 2]), $fenster, [], [...$gebucht, ...$gebucht], $frueh, $tz);
pruefe('2 Plätze, 2 gebucht → ausgebucht', isset($s[$ts('2027-01-17 08:00')]), false);

$s = Slots::berechnen(array_replace($aktion, ['raster' => 30]), [array_replace($fenster[0], ['datum_bis' => '2027-01-17'])], [], [], $frueh, $tz);
pruefe('Taktung 30 Min. bei 45 Min. Dauer', count($s), 17);

$sommer = [['datum_von' => '2027-03-28', 'datum_bis' => '2027-03-28', 'zeit_von' => '08:00', 'zeit_bis' => '09:00', 'wochentage' => '1234567']];
$s = Slots::berechnen(array_replace($aktion, ['dauer' => 60, 'raster' => 60]), $sommer, [], [], $frueh, $tz);
pruefe('Zeitumstellung: 08:00 Sommerzeit = 06:00 UTC', gmdate('H:i', (int) array_key_first($s)), '06:00');

pruefe('Zeitraum für Kalenderabfrage', Slots::zeitraum($fenster, $tz), [$ts('2027-01-17 08:00'), $ts('2027-01-19 17:00')]);
pruefe('Uhrzeit 8:05', Slots::uhrzeit('8:05'), [8, 5]);
pruefe('Uhrzeit ungültig', Slots::uhrzeit('25:00'), null);

// --- iCalendar lesen
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
    . "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=\"Europe/Berlin\":20270117T100000\r\nDTEND;TZID=Europe/Berlin:20270117T110000\r\nSUMMARY:Besprechung\\, intern\r\n"
    . "BEGIN:VALARM\r\nTRIGGER:-PT15M\r\nACTION:DISPLAY\r\nEND:VALARM\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:b\r\nDTSTART:20270117T130000Z\r\nDURATION:PT1H30M\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:c\r\nDTSTART;VALUE=DATE:20270118\r\nDTEND;VALUE=DATE:20270119\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:d\r\nDTSTART;TZID=W. Europe Standard Time:20270119T090000\r\nDTEND;TZID=W. Europe Standard Time:20270119T093000\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\n"
    . "BEGIN:VEVENT\r\nUID:e-mit-sehr-langer-\r\n kennung\r\nDTSTART:20270120T080000\r\nEND:VEVENT\r\n"
    . "END:VCALENDAR\r\n";
$t = Ical::termine($ics, $tz);
pruefe('5 Termine gelesen', count($t), 5);
pruefe('TZID in Anführungszeichen', $t[0]['beginn'], $ts('2027-01-17 10:00'));
pruefe('Text entschlüsselt', $t[0]['titel'], 'Besprechung, intern');
pruefe('UTC + DURATION', $t[1]['ende'] - $t[1]['beginn'], 5400);
pruefe('TRANSPARENT erkannt', $t[1]['transparent'], true);
pruefe('Ganztägig: Beginn lokal 00:00', $t[2]['beginn'], $ts('2027-01-18 00:00'));
pruefe('Ganztägig: Ende Folgetag', $t[2]['ende'], $ts('2027-01-19 00:00'));
pruefe('Windows-Zeitzone', $t[3]['beginn'], $ts('2027-01-19 09:00'));
pruefe('CANCELLED erkannt', $t[3]['abgesagt'], true);
pruefe('gefaltete Zeile', $t[4]['uid'], 'e-mit-sehr-langer-kennung');
pruefe('Ohne Zeitzone = lokale Zeit', $t[4]['beginn'], $ts('2027-01-20 08:00'));
pruefe('Dauer P1W', Ical::dauer('P1W'), 604800);

// --- iCalendar schreiben
$aus = Ical::kalender(['uid' => 'tb-1-x@terminbuchung', 'beginn' => $ts('2027-01-17 08:00'), 'ende' => $ts('2027-01-17 08:45'),
    'titel' => 'Mietergespräch: Müller, Hans', 'beschreibung' => str_repeat('Äöü ', 40) . "\nZeile 2; Ende", 'ort' => 'Rodauer Weg 29']);
$zeilenOk = true;
foreach (explode("\r\n", $aus) as $z) {
    $zeilenOk = $zeilenOk && strlen($z) <= 75;
}
pruefe('alle Zeilen ≤ 75 Oktette', $zeilenOk, true);
pruefe('UTF-8 nicht zerteilt', mb_check_encoding(str_replace("\r\n ", '', $aus), 'UTF-8'), true);
$zurueck = Ical::termine($aus, $tz)[0];
pruefe('Rundreise Beginn', $zurueck['beginn'], $ts('2027-01-17 08:00'));
pruefe('Rundreise Titel mit Komma', $zurueck['titel'], 'Mietergespräch: Müller, Hans');
pruefe('Endet mit CRLF', str_ends_with($aus, "END:VCALENDAR\r\n"), true);

// --- Felder
$auswahl = ['id' => 1, 'typ' => 'auswahl', 'pflicht' => 1, 'optionen' => "Erstgespräch\nFolgetermin", 'bezeichnung' => 'Art', 'hinweis' => ''];
pruefe('Pflichtfeld leer', Felder::pruefen($auswahl, ''), 'Bitte treffen Sie eine Auswahl.');
pruefe('Auswahl gültig', Felder::pruefen($auswahl, 'Folgetermin'), null);
pruefe('Auswahl ungültig', Felder::pruefen($auswahl, 'Hack'), 'Bitte eine der Möglichkeiten wählen.');
$mehr = ['id' => 2, 'typ' => 'mehrfach', 'pflicht' => 0, 'optionen' => "A\nB", 'bezeichnung' => 'M', 'hinweis' => ''];
pruefe('Mehrfach filtert Unbekanntes', Felder::wert($mehr, ['A', 'X', 'B']), ['A', 'B']);
$mail = ['id' => 3, 'typ' => 'email', 'pflicht' => 0, 'optionen' => '', 'bezeichnung' => 'E', 'hinweis' => ''];
pruefe('E-Mail optional leer ok', Felder::pruefen($mail, ''), null);
pruefe('E-Mail ungültig', Felder::pruefen($mail, 'kein-at'), 'Bitte eine gültige E-Mail-Adresse angeben.');
pruefe('Text wird gekürzt/normalisiert', Felder::wert(['typ' => 'text'], "  a \n  b "), 'a b');
pruefe('HTML wird escaped', str_contains(Felder::html(['id' => 4, 'typ' => 'text', 'pflicht' => 0, 'optionen' => '', 'bezeichnung' => '<b>', 'hinweis' => ''], '"><script>', null), '<script>'), false);
pruefe('Angaben ohne leere optionale Felder', Felder::angaben([$auswahl, $mail], [1 => 'Folgetermin', 3 => '']), [['Art', 'Folgetermin']]);

// --- Nutzer: Verschlüsselung und Passwörter
$geheim = Nutzer::verschluesseln('app-passwort-ÄÖÜ-123');
pruefe('Verschlüsselt mit Versionspräfix', str_starts_with($geheim, 'v1:'), true);
pruefe('Klartext nicht enthalten', str_contains($geheim, 'app-passwort'), false);
pruefe('Entschlüsseln liefert Original', Nutzer::entschluesseln($geheim), 'app-passwort-ÄÖÜ-123');
pruefe('Zufälliger IV: zwei Verschlüsselungen verschieden', Nutzer::verschluesseln('x') !== Nutzer::verschluesseln('x'), true);
$manipuliert = substr($geheim, 0, -2) . (substr($geheim, -2, 1) === 'A' ? 'B' : 'A') . substr($geheim, -1);
try {
    Nutzer::entschluesseln($manipuliert);
    $erkannt = false;
} catch (RuntimeException) {
    $erkannt = true;
}
pruefe('Manipulation wird erkannt (GCM)', $erkannt, true);
pruefe('Leerer Wert bleibt leer', Nutzer::entschluesseln(''), '');
pruefe('Passwort zu kurz', Nutzer::passwortFehler('kurz') !== null, true);
pruefe('Passwort ok', Nutzer::passwortFehler('lang-genug-123'), null);
pruefe('Zufallspasswort 14 Zeichen', strlen(Nutzer::zufallsPasswort()), 14);

// --- Design-Vorlagen
[$v, $f] = Vorlagen::normalisieren(['name' => ' Test ', 'akzent' => '#ABCDEF', 'akzent2' => 'rot', 'radius' => '99', 'schrift' => 'comic', 'kopf_stil' => 'balken', 'zierleiste' => '1']);
pruefe('Vorlage: keine Fehler', $f, []);
pruefe('Vorlage: Name getrimmt', $v['name'], 'Test');
pruefe('Vorlage: Farbe klein geschrieben', $v['akzent'], '#abcdef');
pruefe('Vorlage: ungültige Farbe → Standard', $v['akzent2'], Vorlagen::STANDARD['akzent2']);
pruefe('Vorlage: Rundung begrenzt', $v['radius'], 24);
pruefe('Vorlage: unbekannte Schrift → system', $v['schrift'], 'system');
[, $f] = Vorlagen::normalisieren(['name' => '', 'logo_url' => 'javascript:alert(1)']);
pruefe('Vorlage: Name und Logo-Adresse werden bemängelt', count($f), 2);
[$v] = Vorlagen::normalisieren(['name' => 'x', 'css' => '.a{color:red}</style><script>alert(1)</script>']);
pruefe('Vorlage: eigenes CSS kann <style> nicht verlassen', str_contains(Vorlagen::css($v), '<'), false);
$z = Vorlagen::zuZeile(Vorlagen::mitgeliefert()[0]);
$zurueck = Vorlagen::ausZeile(['id' => 7, 'name' => $z['name'], 'daten' => $z['daten']]);
pruefe('Vorlage: Speichern und Laden verlustfrei', array_diff_key($zurueck, ['id' => 1]), Vorlagen::mitgeliefert()[0]);
$css = Vorlagen::css($zurueck);
pruefe('Vorlage Modern: Königsblau', str_contains($css, '--akzent:#0601a5'), true);
pruefe('Vorlage Modern: Montserrat eingebunden', str_contains($css, 'fonts/Montserrat-600.woff'), true);
pruefe('Vorlage Modern: Balken und Zierleiste', str_contains($css, 'clip-path') && str_contains($css, 'h1::after'), true);
foreach (Vorlagen::mitgeliefert() as $m) {
    pruefe('Mitgelieferte Vorlage gültig: ' . $m['name'], Vorlagen::normalisieren($m), [$m, []]);
}
foreach (['Montserrat-500.woff', 'Montserrat-600.woff', 'OpenSans-400.woff', 'OpenSans-600.woff', 'HankenGrotesk.woff2'] as $schrift) {
    pruefe("Schriftdatei $schrift vorhanden", is_file(__DIR__ . "/../public/assets/fonts/$schrift"), true);
}
$sachlich = Vorlagen::css(Vorlagen::mitgeliefert()[1]);
pruefe('Vorlage Sachlich: Navy-Blau und Hanken Grotesk', str_contains($sachlich, '--akzent:#1c3b8e') && str_contains($sachlich, 'fonts/HankenGrotesk.woff2'), true);
pruefe('Vorlage Sachlich: fette Überschriften', str_contains($sachlich, 'h1,h2{font-weight:700}'), true);

// --- Terminauswahl (Kalender + Uhrzeiten)
$ts = fn (string $d) => (new DateTimeImmutable($d, tz()))->getTimestamp();
$frei = [['beginn' => $ts('2026-12-07 08:00'), 'frei' => 1], ['beginn' => $ts('2026-12-07 13:45'), 'frei' => 2],
    ['beginn' => $ts('2026-12-08 09:00'), 'frei' => 1], ['beginn' => $ts('2027-01-12 10:00'), 'frei' => 1]];
$sichtbar = function (string $h, string $art): array {
    preg_match_all('/data-' . $art . '="([^"]+)"(?! hidden)>/', $h, $m);
    return $m[1];
};
$h = terminwahl_html($frei);
pruefe('Terminwahl: ein Monat sichtbar (erster freier Monat)', $sichtbar($h, 'monat'), ['2026-12']);
pruefe('Terminwahl: Monate von Dezember bis Januar', substr_count($h, 'class="monat"'), 2);
pruefe('Terminwahl: erster freier Tag gewählt', $sichtbar($h, 'tag'), ['2026-12-07']);
pruefe('Terminwahl: freie Tage als Knöpfe', substr_count($h, 'name="tag"'), 3);
pruefe('Terminwahl: Uhrzeiten aller Tage enthalten', substr_count($h, 'name="slot"'), 4);
pruefe('Terminwahl: Dezember 2026 beginnt dienstags', str_contains($h, '<tbody><tr><td></td><td><span class="tag-leer">1</span>'), true);
pruefe('Terminwahl: Monatsnavigation vor', str_contains($h, 'name="monat" value="2027-01" class="monat-nav vor"'), true);
$h = terminwahl_html($frei, 0, '2026-12-08');
pruefe('Terminwahl: Tag aus Formular', $sichtbar($h, 'tag'), ['2026-12-08']);
$h = terminwahl_html($frei, 0, '', '2027-01');
pruefe('Terminwahl: Monat aus Formular wählt dessen ersten freien Tag', [$sichtbar($h, 'monat'), $sichtbar($h, 'tag')], [['2027-01'], ['2027-01-12']]);
$h = terminwahl_html($frei, $ts('2026-12-08 09:00'));
pruefe('Terminwahl: Tag des gewählten Termins', $sichtbar($h, 'tag'), ['2026-12-08']);
pruefe('Terminwahl: gewählter Termin markiert', substr_count($h, 'class="slot aktiv"'), 1);
$h = terminwahl_html($frei, 0, '1999-01-01', 'quatsch');
pruefe('Terminwahl: ungültige Eingaben → erster freier Tag', [$sichtbar($h, 'monat'), $sichtbar($h, 'tag')], [['2026-12'], ['2026-12-07']]);
pruefe('Terminwahl: Plätze nur bei mehreren', [str_contains(terminwahl_html($frei, 0, '', '', true), '2 frei'), str_contains(terminwahl_html($frei), ' frei</small>')], [true, false]);
pruefe('Terminwahl: ohne freie Termine leer', terminwahl_html([]), '');

// --- Benachrichtigung an den Mitarbeiter
pruefe('Benachrichtigung: Mitarbeiter immer dabei', Buchung::benachrichtigungAn(['benachrichtigung' => ''], 'anna@example.de'), ['anna@example.de']);
pruefe('Benachrichtigung: weitere Empfänger, Doppelte nur einmal', Buchung::benachrichtigungAn(['benachrichtigung' => 'Anna@Example.de, buero@example.de; kaputt'], 'anna@example.de'), ['anna@example.de', 'buero@example.de']);
pruefe('Benachrichtigung: ohne Mitarbeiter-Adresse nur das Feld', Buchung::benachrichtigungAn(['benachrichtigung' => 'buero@example.de'], ''), ['buero@example.de']);

// --- Anmeldung per E-Mail-Adresse
pruefe('Anmeldename = E-Mail klein und getrimmt', Nutzer::anmeldename('  Anna.Berger@Example.DE '), 'anna.berger@example.de');

// --- config.php im Docker-Image (Werte aus Umgebungsvariablen)
$envAlt = getenv();
foreach (['TB_ADMIN_PASSWORT_HASH' => '$2y$10$abc/def', 'TB_MAIL_TESTMODUS' => 'false', 'TB_SMTP_PORT' => '465',
    'TB_EINBETTEN_ERLAUBT' => 'https://a.example, https://b.example', 'TB_BASIS_URL' => 'https://termine.example/'] as $k => $w) {
    putenv("$k=$w");
}
putenv('TB_SCHLUESSEL');
$dc = require __DIR__ . '/../deploy/config.env.php';
pruefe('Docker-Config: Hash mit $ unverändert', $dc['admin']['passwort_hash'], '$2y$10$abc/def');
pruefe('Docker-Config: Testmodus aus', $dc['mail']['testmodus'], false);
pruefe('Docker-Config: Port als Zahl', $dc['mail']['smtp_port'], 465);
pruefe('Docker-Config: Einbetten als Liste', $dc['einbetten_erlaubt'], ['https://a.example', 'https://b.example']);
pruefe('Docker-Config: basis_url ohne / am Ende', $dc['basis_url'], 'https://termine.example');
pruefe('Docker-Config: fehlender Wert = Standard', [$dc['schluessel'], $dc['admin']['benutzer']], ['', 'admin']);
putenv('TB_MAIL_TESTMODUS');
pruefe('Docker-Config: Testmodus ohne Angabe an', (require __DIR__ . '/../deploy/config.env.php')['mail']['testmodus'], true);
foreach (['TB_ADMIN_PASSWORT_HASH', 'TB_SMTP_PORT', 'TB_EINBETTEN_ERLAUBT', 'TB_BASIS_URL'] as $k) {
    putenv($k);
}

// --- Einbetten erlaubt (CSP frame-ancestors)
pruefe('Einbetten: Pfad wird abgeschnitten, Host klein', einbetten_pruefen("https://Cloud.Example.de/apps/external/1\nhttps://cloud.example.de/"), [['https://cloud.example.de'], []]);
pruefe('Einbetten: Port, Subdomain-Platzhalter, http', einbetten_pruefen('https://nc.example.de:8443, *.x https://*.example.org http://intern.example'),
    [['https://nc.example.de:8443', 'https://*.example.org', 'http://intern.example'], ['*.x']]);
pruefe('Einbetten: nichts Fremdes in den Header', einbetten_pruefen(["https://a.example;script-src *", "'unsafe-inline'", 'javascript:alert(1)', "https://a.example\r\nX-Kopf: 1"])[0], []);
pruefe('Einbetten: leer bleibt leer', einbetten_pruefen(" \n ,"), [[], []]);

// --- Migration v4: Anmeldename wird die E-Mail-Adresse (eigene Datenbank in einem Temp-Ordner)
if (!extension_loaded('pdo_sqlite')) {
    echo "(Migrationstest übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    $tmp = sys_get_temp_dir() . '/tb-mig-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    $alt = new PDO("sqlite:$tmp/termine.sqlite");
    $alt->exec("CREATE TABLE nutzer (id INTEGER PRIMARY KEY, benutzername TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, email TEXT NOT NULL DEFAULT '',
        passwort_hash TEXT NOT NULL DEFAULT '', passwort_aendern INTEGER NOT NULL DEFAULT 1, aktiv INTEGER NOT NULL DEFAULT 1,
        caldav_benutzer TEXT NOT NULL DEFAULT '', caldav_passwort TEXT NOT NULL DEFAULT '', erstellt INTEGER NOT NULL DEFAULT 0, letzte_anmeldung INTEGER);
        INSERT INTO nutzer (id, benutzername, name, email) VALUES (1, 'aberger', 'Anna', ' Anna@Example.de'), (2, 'ohne', 'Otto', ''),
            (3, 'doppelt', 'Dora', 'anna@example.de'), (4, 'bmeier', 'Bernd', 'bernd@example.de');
        PRAGMA user_version = 3;");
    $alt = null;
    file_put_contents("$tmp/config.php", '<?php return ' . var_export(['schluessel' => 'x', 'daten_dir' => $tmp], true) . ';');
    $befehl = 'TB_CONFIG=' . escapeshellarg("$tmp/config.php") . ' ' . escapeshellarg(PHP_BINARY) . ' -r '
        . escapeshellarg('require ' . var_export(__DIR__ . '/../src/bootstrap.php', true) . '; Db::pdo();') . ' 2>&1';
    exec($befehl, $ausgabe, $rc);
    pruefe('Migration v4: läuft ohne Fehler', [$rc, implode("\n", $ausgabe)], [0, '']);
    $neu = new PDO("sqlite:$tmp/termine.sqlite");
    pruefe('Migration v4: Version', (int) $neu->query('PRAGMA user_version')->fetchColumn(), 4);
    pruefe('Migration v4: Anmeldenamen (Doppelte und Konten ohne E-Mail behalten den alten)',
        $neu->query('SELECT id, benutzername FROM nutzer ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),
        [1 => 'anna@example.de', 2 => 'ohne', 3 => 'doppelt', 4 => 'bernd@example.de']);
    $neu = null;
    array_map('unlink', glob("$tmp/{,.}[!.]*", GLOB_BRACE));
    rmdir($tmp);
}

// --- Doppelbuchung: Buchungen anderer Aktionen derselben Person sperren die Zeit
if (!extension_loaded('pdo_sqlite')) {
    echo "(Test zur Doppelbuchung übersprungen: pdo_sqlite fehlt in diesem PHP)\n";
} else {
    // Ergebnis: Zahl der freien Termine der zweiten Aktion (36 ohne Sperre) bei einer Buchung in der ersten
    $freieTermine = function (array $einstellungen, int $zweiterBesitzer = 1): string {
        $tmp = sys_get_temp_dir() . '/tb-slots-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        $einstellungen += ['schluessel' => 'x', 'daten_dir' => $tmp];
        file_put_contents("$tmp/config.php", '<?php return ' . var_export($einstellungen, true) . ';');
        file_put_contents("$tmp/run.php", '<?php
            require ' . var_export(__DIR__ . '/../src/bootstrap.php', true) . ';
            foreach ([1, 2] as $n) {
                Db::einfuegen("nutzer", ["id" => $n, "benutzername" => "u$n@example.invalid", "name" => "U$n", "erstellt" => 0]);
            }
            foreach ([1 => 1, 2 => ' . $zweiterBesitzer . '] as $id => $besitzer) {
                Db::einfuegen("aktionen", ["id" => $id, "slug" => "a$id", "titel" => "A$id", "dauer" => 45, "raster" => 45, "vorlauf" => 0, "nutzer_id" => $besitzer]);
                Db::einfuegen("zeitfenster", ["aktion_id" => $id, "datum_von" => "2099-01-05", "datum_bis" => "2099-01-07", "zeit_von" => "08:00", "zeit_bis" => "17:00", "wochentage" => "1234567"]);
            }
            $beginn = (new DateTimeImmutable("2099-01-05 08:00", tz()))->getTimestamp();
            Db::einfuegen("buchungen", ["aktion_id" => 1, "beginn" => $beginn, "ende" => $beginn + 2700, "name" => "N", "email" => "n@example.invalid", "uid" => "u1", "token" => "t1", "erstellt" => 0]);
            echo count(Buchung::freieTermine(Buchung::aktion(2)));
        ');
        $vorher = getenv('TB_CONFIG');
        putenv("TB_CONFIG=$tmp/config.php");
        $ausgabe = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tmp/run.php") . ' 2>&1', $ausgabe);
        putenv("TB_CONFIG=$vorher");
        array_map('unlink', glob("$tmp/{,.}[!.]*", GLOB_BRACE));
        rmdir($tmp);
        return implode("\n", $ausgabe);
    };
    pruefe('Doppelbuchung: andere Aktion derselben Person ist gesperrt', $freieTermine([]), '35');
    pruefe('Doppelbuchung: Aktion einer anderen Person bleibt frei', $freieTermine([], 2), '36');
    pruefe('Doppelbuchung: Sperre lässt sich abschalten', $freieTermine(['andere_aktionen_sperren' => false]), '36');
}

// --- Host-Header: ohne feste Adresse nur vertraute Hosts
$vorgabe = config()['vertraute_hosts'];
pruefe('Host: localhost mit und ohne Port', [host_vertraut('localhost', $vorgabe), host_vertraut('LOCALHOST:8080', $vorgabe), host_vertraut('127.0.0.1', $vorgabe), host_vertraut('[::1]:8080', $vorgabe)], [true, true, true, true]);
pruefe('Host: fremde und leere Werte', [host_vertraut('boese.example', $vorgabe), host_vertraut('localhost.boese.example', $vorgabe), host_vertraut('localhost@boese.example', $vorgabe), host_vertraut('', $vorgabe)], [false, false, false, false]);
pruefe('Host: eigene Liste ersetzt die Vorgabe', [host_vertraut('Intern.Example:8096', ['intern.example']), host_vertraut('localhost', ['intern.example'])], [true, false]);
pruefe('Host: ungültige Einträge werden erkannt', ungueltige_vertraute_hosts(['intern.example', '[::1]', 'https://a.example', 'a.example/pfad', 'a b', 'a.example:80']), ['https://a.example', 'a.example/pfad', 'a b', 'a.example:80']);
putenv('TB_VERTRAUTE_HOSTS=intern.example, 192.168.1.5');
putenv('TB_ANDERE_AKTIONEN_SPERREN=false');
$ausUmgebung = require __DIR__ . '/../deploy/config.env.php';
putenv('TB_VERTRAUTE_HOSTS');
putenv('TB_ANDERE_AKTIONEN_SPERREN');
pruefe('Docker: Umgebungsvariablen kommen an', [$ausUmgebung['vertraute_hosts'], $ausUmgebung['andere_aktionen_sperren']], [['intern.example', '192.168.1.5'], false]);
pruefe('Docker: ohne TB_VERTRAUTE_HOSTS gilt die Vorgabe', array_key_exists('vertraute_hosts', require __DIR__ . '/../deploy/config.env.php'), false);

echo ($fehler === 0 ? "✓ alle $anzahl Prüfungen bestanden\n" : "$fehler von $anzahl Prüfungen fehlgeschlagen\n");
exit($fehler === 0 ? 0 : 1);
