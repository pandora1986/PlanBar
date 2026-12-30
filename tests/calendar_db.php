<?php
declare(strict_types=1);

// Datenbank-Szenario: Welche Kalender eine Terminaktion nutzt (Profil, keiner, eigener) und wo eine Absage den Termin
// entfernt. Der Kalender-Server wird über Http::$transport nachgebildet. Wird von tests/run.php in einem eigenen Prozess
// gestartet (braucht pdo_sqlite). Ausgabe: eine Zeile je fehlgeschlagener Prüfung, Exit-Code 0 = alles bestanden.

$tmp = sys_get_temp_dir() . '/pb-cal-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents("$tmp/config.php", '<?php return ' . var_export(['secret_key' => 'x', 'data_dir' => $tmp,
    'base_url' => 'https://termine.example.invalid', 'caldav' => ['user' => 'zentral', 'password' => 'geheim']], true) . ';');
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
        echo "✗ Kalender: $name\n  erwartet: " . var_export($expected, true) . "\n  erhalten: " . var_export($actual, true) . "\n";
    }
}

// Nachgebildeter Kalender-Server: merkt sich die Aufrufe als „METHODE Adresse“ (ohne Termin-Datei)
$calls = [];
Http::$transport = function (string $method, string $url) use (&$calls): array {
    $calls[] = $method . ' ' . preg_replace('~[^/]+\.ics$~', '', $url);
    return match ($method) {
        'REPORT' => [207, '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:"/>'],
        'PUT' => [201, ''],
        'DELETE' => [204, ''],
        default => [405, ''],
    };
};
$take = function () use (&$calls): array {
    $c = $calls;
    $calls = [];
    return $c;
};

$x = 'https://cal.example.invalid/x/';
$private = 'https://cal.example.invalid/privat/';
$user = Db::insert('users', ['username' => 'p@example.invalid', 'name' => 'Planerin', 'email' => 'p@example.invalid', 'created' => time(),
    'calendar_url' => $x, 'conflict_urls' => "$private\n$x"]);
$day = (new DateTimeImmutable('today', tz()))->modify('+3 days')->format('Y-m-d');
$type = function (string $slug, array $extra) use ($user, $day): array {
    $id = Db::insert('event_types', $extra + ['slug' => $slug, 'title' => $slug, 'duration' => 60, 'interval' => 60, 'lead_time' => 0,
        'seats' => 1, 'cancel_hours' => 0, 'active' => 1, 'user_id' => $user, 'created' => time()]);
    Db::insert('time_windows', ['event_type_id' => $id, 'date_from' => $day, 'date_to' => $day, 'time_from' => '09:00', 'time_to' => '12:00', 'weekdays' => '1234567']);
    return Booking::eventType($id);
};
$booking = function (array $et) use ($day): array {
    static $n = 0;
    $n++;
    $start = (new DateTimeImmutable("$day 09:00", tz()))->getTimestamp() + $n * 3600;
    $id = Db::insert('bookings', ['event_type_id' => (int) $et['id'], 'start' => $start, 'end' => $start + 3600, 'name' => 'K', 'email' => 'k@example.invalid',
        'uid' => "u$n@planbar", 'token' => "t$n", 'status' => 'confirmed', 'created' => time()]);
    return Db::one('SELECT * FROM bookings WHERE id = ?', [$id]);
};

// Standard: Kalender aus dem Profil, doppelte Adressen nur einmal
$profile = $type('profil', []);
check('Profil: Modus ist Standard', $profile['calendar_mode'], 'profile');
check('Profil: Kalenderliste', Booking::calendar($profile), [$x, $private]);
Booking::freeSlots($profile);
check('Profil: freie Termine fragen beide Kalender ab', $take(), ["REPORT $x", "REPORT $private"]);
$b = $booking($profile);
check('Profil: Eintrag in den Zielkalender', [Booking::toCalendar($b, $profile), $take()], [true, ["PUT $x"]]);
check('Profil: Buchung merkt sich den Kalender', Db::value('SELECT calendar_url FROM bookings WHERE id = ?', [$b['id']]), $x);

// Kalender im Profil wechseln: neue Termine gehen in den neuen, die Absage entfernt den alten Termin dort, wo er steht
$newCalendar = 'https://cal.example.invalid/neu/';
Db::update('users', $user, ['calendar_url' => $newCalendar]);
$b2 = $booking($profile);
Booking::toCalendar($b2, $profile);
check('Profilwechsel: neuer Termin in den neuen Kalender', $take(), ["PUT $newCalendar"]);
Booking::cancel(Db::one('SELECT * FROM bookings WHERE id = ?', [$b['id']]), $profile, true, false);
check('Profilwechsel: Absage löscht im alten Kalender', array_values(preg_grep('/^DELETE/', $take())), ["DELETE $x"]);
check('Profilwechsel: Status entfernt', Db::value('SELECT calendar_status FROM bookings WHERE id = ?', [$b['id']]), 'removed');

// Kein Kalender
$none = $type('ohne', ['calendar_mode' => 'none']);
Booking::freeSlots($none);
$b3 = $booking($none);
Booking::toCalendar($b3, $none);
check('Ohne Kalender: keine Kalender-Aufrufe', $take(), []);
check('Ohne Kalender: Status aus', Db::value('SELECT calendar_status FROM bookings WHERE id = ?', [$b3['id']]), 'off');
Booking::cancel(Db::one('SELECT * FROM bookings WHERE id = ?', [$b3['id']]), $none, true, false);
check('Ohne Kalender: Absage ohne Kalender-Aufruf', array_values(preg_grep('/^(DELETE|PUT)/', $take())), []);

// Eigener Kalender nur für diese Aktion
$own = 'https://cal.example.invalid/gemeinsam/';
$ownType = $type('eigen', ['calendar_mode' => 'own', 'calendar_url' => $own]);
check('Eigener Kalender: nur dieser', Booking::calendar($ownType), [$own]);
$b4 = $booking($ownType);
Booking::toCalendar($b4, $ownType);
check('Eigener Kalender: Eintrag dort', $take(), ["PUT $own"]);

// Ältere Buchung ohne gemerkten Kalender (vor Version 8): Absage nutzt den aktuellen Kalender der Aktion
$b5 = $booking($profile);
Db::update('bookings', (int) $b5['id'], ['calendar_status' => 'ok']);
Booking::cancel(Db::one('SELECT * FROM bookings WHERE id = ?', [$b5['id']]), $profile, true, false);
check('Ohne gemerkten Kalender: Absage im aktuellen Zielkalender', array_values(preg_grep('/^DELETE/', $take())), ["DELETE $newCalendar"]);

// Veranstaltungen nutzen nie einen Kalender, auch wenn der Mitarbeiter einen hat
check('Veranstaltung: kein Kalender', Booking::calendar(['kind' => 'event', 'calendar_mode' => 'profile', 'user_id' => $user]), []);

exit($errors ? 1 : 0);
