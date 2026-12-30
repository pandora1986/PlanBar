<?php
declare(strict_types=1);

// Datenbank-Szenario für Veranstaltungen in einem Temp-Ordner. Wird von tests/run.php in einem eigenen Prozess gestartet
// (braucht pdo_sqlite). Ausgabe: eine Zeile je fehlgeschlagener Prüfung, Exit-Code 0 = alles bestanden.

$tmp = sys_get_temp_dir() . '/pb-ev-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents("$tmp/config.php", '<?php return ' . var_export(['secret_key' => 'x', 'data_dir' => $tmp, 'base_url' => 'https://termine.example.invalid'], true) . ';');
putenv("PB_CONFIG=$tmp/config.php");
register_shutdown_function(function () use ($tmp) {
    exec('rm -rf ' . escapeshellarg($tmp));
});
require __DIR__ . '/../src/bootstrap.php';

$errors = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $errors;
    if ($actual !== $expected) {
        $errors++;
        echo "✗ Veranstaltung: $name\n  erwartet: " . var_export($expected, true) . "\n  erhalten: " . var_export($actual, true) . "\n";
    }
}
function attempt(callable $f): string
{
    try {
        $f();
        return 'ok';
    } catch (RegistrationNotPossible $e) {
        return $e->getMessage();
    }
}

$user = Db::insert('users', ['username' => 'p@example.invalid', 'name' => 'Planerin', 'email' => 'p@example.invalid', 'created' => time()]);
$start = time() + 7 * 86400;
$id = Db::insert('event_types', ['slug' => 'seminar-test', 'title' => 'Seminar Test', 'intro' => 'Beschreibung', 'location' => 'Saal, Weg 1, 12345 Ort',
    'duration' => 120, 'interval' => 120, 'seats' => 5, 'cancel_hours' => 0, 'active' => 1, 'kind' => 'event', 'user_id' => $user, 'created' => time()]);
Db::insert('events', ['event_type_id' => $id, 'status' => 'published', 'category' => 'Seminar', 'start' => $start, 'end' => $start + 7200,
    'venue' => 'Saal', 'street' => 'Weg 1', 'postal_code' => '12345', 'city' => 'Ort', 'capacity' => 5, 'max_persons' => 3, 'price_cents' => 2500,
    'agenda' => "19:00 Begrüßung\n20:30 Fragen", 'updated' => time()]);
$eventType = Booking::eventType($id);
$register = fn (int $n, string $mail = 'a@example.invalid') => attempt(fn () => Event::register($eventType, 'Anna Muster', $mail, $n, [['Telefon', '0123']]));

check('3 Personen angemeldet', $register(3), 'ok');
check('belegt 3', Event::taken($id), 3);
check('3 weitere passen nicht', $register(3, 'b@example.invalid'), 'Es sind nur noch 2 Plätze frei.');
check('mehr als max_persons abgelehnt', $register(4, 'b@example.invalid'), 'Bitte wählen Sie eine gültige Personenzahl.');
check('2 weitere passen genau', $register(2, 'b@example.invalid'), 'ok');
check('danach ausgebucht', $register(1, 'c@example.invalid'), 'Die Veranstaltung ist leider ausgebucht.');

// Gästeliste (Terminplaner, druckfertig): nur bestätigte Anmeldungen der eigenen Veranstaltung
require __DIR__ . '/../src/guest_list.php';
$render = function (int $eventTypeId, int $userId): string {
    ob_start();
    guest_list_page($eventTypeId, $userId);
    return (string) ob_get_clean();
};
$guestList = $render($id, $user);
check('Gästeliste: Summe Anmeldungen und Personen', str_contains($guestList, '2 Anmeldungen · 5 Personen · 5 Plätze'), true);
check('Gästeliste: Zusatzfrage als Spalte, Teilnehmer drin', [str_contains($guestList, '<th>Telefon</th>'), substr_count($guestList, 'Anna Muster')], [true, 2]);
check('Gästeliste: druckbar ohne Inline-Skript', [str_contains($guestList, 'data-print'), str_contains($guestList, 'onclick')], [true, false]);
$stranger = Db::insert('users', ['username' => 'x@example.invalid', 'name' => 'Fremd', 'email' => 'x@example.invalid', 'created' => time()]);
check('Gästeliste: fremde Veranstaltung nicht sichtbar', str_contains($render($id, $stranger), 'Anna Muster'), false);

$list = Event::publicList(time());
check('öffentliche Liste: 1 Veranstaltung', count($list), 1);
check('öffentliche Liste: 0 frei, Anmeldung zu', [$list[0]['seats_free'], $list[0]['registration_open']], [0, false]);
check('öffentliche Liste: Anmelde-URL', $list[0]['url'], 'https://termine.example.invalid/seminar-test');
check('öffentliche Liste: Ablauf zerlegt', $list[0]['agenda'][1], ['time' => '20:30', 'title' => 'Fragen']);
$json = json_encode($list, JSON_UNESCAPED_UNICODE);
check('öffentliche Liste enthält keine Teilnehmerdaten', [str_contains($json, '@'), str_contains($json, 'Anna'), str_contains($json, '0123')], [false, false, false]);

$b = Db::one("SELECT * FROM bookings WHERE email = 'b@example.invalid'");
Booking::cancel($b, $eventType, false);
check('Storno gibt 2 Plätze frei', Event::taken($id), 3);
check('Kalender bleibt unberührt', Db::value('SELECT calendar_status FROM bookings WHERE id = ?', [$b['id']]), 'off');

Db::execute('UPDATE events SET registration_deadline = ? WHERE event_type_id = ?', [time() - 60, $id]);
check('nach Anmeldeschluss geschlossen', $register(1, 'd@example.invalid'), 'Die Anmeldung zu dieser Veranstaltung ist geschlossen.');
Db::execute("UPDATE events SET registration_deadline = NULL, status = 'draft' WHERE event_type_id = ?", [$id]);
check('Entwurf ist nicht öffentlich', count(Event::publicList(time())), 0);
check('Entwurf nimmt keine Anmeldungen an', $register(1, 'd@example.invalid'), 'Die Anmeldung zu dieser Veranstaltung ist geschlossen.');
Db::execute("UPDATE events SET status = 'published' WHERE event_type_id = ?", [$id]);

// Veröffentlichte Veranstaltungen sperren die Terminaktionen derselben Person, auch ohne Anmeldungen
$tag = (new DateTimeImmutable('2099-01-05', tz()));
$event2 = Db::insert('event_types', ['slug' => 'abend', 'title' => 'Abend', 'duration' => 120, 'interval' => 120, 'seats' => 10, 'active' => 1, 'kind' => 'event', 'user_id' => $user, 'created' => 0]);
Db::insert('events', ['event_type_id' => $event2, 'status' => 'published', 'start' => $tag->setTime(10, 0)->getTimestamp(), 'end' => $tag->setTime(12, 0)->getTimestamp(), 'capacity' => 10]);
$other = Db::insert('users', ['username' => 'o@example.invalid', 'name' => 'Andere', 'created' => 0]);
$slots = function (int $owner) use ($tag): int {
    static $n = 0;
    $n++;
    $id = Db::insert('event_types', ['slug' => "sprechstunde-$n", 'title' => 'Sprechstunde', 'duration' => 60, 'interval' => 60, 'lead_time' => 0, 'user_id' => $owner, 'created' => 0]);
    Db::insert('time_windows', ['event_type_id' => $id, 'date_from' => $tag->format('Y-m-d'), 'date_to' => $tag->format('Y-m-d'), 'time_from' => '08:00', 'time_to' => '16:00', 'weekdays' => '1234567']);
    return count(Booking::freeSlots(Booking::eventType($id)));
};
check('Sperre: Veranstaltung 10–12 Uhr blockiert 2 von 8 Terminen derselben Person', $slots($user), 6);
check('Sperre: andere Person bleibt frei', $slots($other), 8);
Db::execute("UPDATE events SET status = 'draft' WHERE event_type_id = ?", [$event2]);
check('Sperre: Entwurf blockiert nicht', $slots($user), 8);

check('Absage storniert die verbliebene Anmeldung', Event::cancelEvent($eventType), 1);
check('nach Absage: Status und keine Belegung', [Event::load($id)['status'], Event::taken($id)], ['cancelled', 0]);
check('abgesagte Veranstaltung bleibt mit Status in der Liste', Event::publicList(time())[0]['status'] ?? null, 'cancelled');
check('abgesagt: keine Anmeldung mehr', $register(1, 'e@example.invalid'), 'Die Anmeldung zu dieser Veranstaltung ist geschlossen.');

$mails = array_map(fn ($f) => quoted_printable_decode((string) file_get_contents($f)), glob("$tmp/mails/*.eml") ?: []);
$with = fn (string ...$texts) => count(array_filter($mails, fn ($m) => !array_filter($texts, fn ($t) => !str_contains($m, $t))));
check('Bestätigung mit Personenzahl und Preis', $with('vielen Dank für Ihre Anmeldung', "Personen: 3\r\nPreis: 25 € pro Person, zusammen 75 €"), 1);
check('Bestätigung mit Absage-Link und Kalenderdatei', $with('vielen Dank für Ihre Anmeldung', 'Teilnahme absagen', '/storno.php?t=', 'termin.ics'), 2);
check('Benachrichtigung an die Planerin mit Belegung', $with('Belegt: 3 von 5 Plätzen'), 1);
check('Storno-Bestätigung an Teilnehmer', $with('wurde wie gewünscht storniert'), 1);
check('Absage-Mail an Teilnehmer', $with('leider müssen wir die folgende Veranstaltung absagen'), 1);

Db::execute('UPDATE events SET start = ?, end = ? WHERE event_type_id = ?', [time() - 7200, time() - 60, $id]);
check('vergangene Veranstaltungen fallen aus der Liste', count(Event::publicList(time())), 0);

exit($errors === 0 ? 0 : 1);
