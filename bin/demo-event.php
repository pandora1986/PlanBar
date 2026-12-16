<?php
declare(strict_types=1);

// Legt die Beispiel-Veranstaltung „demo-veranstaltung“ an (Staging/Test) oder schiebt sie in die Zukunft,
// wenn sie schon vorbei ist. Gehört dem Demo-Mitarbeiter aus bin/demo.php. Aufruf: php bin/demo-event.php

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$user = User::byUsername('demo@example.invalid');
if (!$user) {
    fwrite(STDERR, "Demo-Mitarbeiter fehlt, zuerst php bin/demo.php ausführen.\n");
    exit(1);
}
$day = (new DateTimeImmutable('today', tz()))->modify('+21 days');
$start = $day->setTime(19, 0)->getTimestamp();
$times = ['start' => $start, 'end' => $start + 2 * 3600, 'doors_open' => $start - 15 * 60, 'updated' => time()];

$id = (int) Db::value("SELECT id FROM event_types WHERE slug = 'demo-veranstaltung'");
if ($id > 0) {
    if ((int) Db::value('SELECT end FROM events WHERE event_type_id = ?', [$id]) < time()) {
        Db::execute("UPDATE events SET start = ?, end = ?, doors_open = ?, updated = ?, status = 'published' WHERE event_type_id = ?", [...array_values($times), $id]);
        Db::execute("UPDATE bookings SET start = ?, end = ? WHERE event_type_id = ? AND status = 'confirmed'", [$times['start'], $times['end'], $id]);
        echo 'Veranstaltung „demo-veranstaltung“ auf ' . $day->format('d.m.Y') . " verschoben.\n";
    } else {
        echo "Veranstaltung „demo-veranstaltung“ existiert bereits.\n";
    }
    exit;
}

$event = ['status' => 'published', 'category' => 'Infoabend', 'subtitle' => 'Beispiel für eine Veranstaltung mit Anmeldung',
    'summary' => 'Ein Abend mit Vortrag und Zeit für Fragen. Diese Veranstaltung ist ein Beispiel für Test und Vorführung.',
    'audience' => 'Alle, die die Anmeldung ausprobieren möchten.', 'venue' => 'Gemeindesaal', 'street' => 'Musterweg 1',
    'postal_code' => '12345', 'city' => 'Musterstadt', 'venue_note' => 'Parkplätze im Hof. Der Saal ist ebenerdig erreichbar.',
    'agenda' => "18:45 Einlass\n19:00 Begrüßung\n19:15 Vortrag\n20:30 Ihre Fragen", 'speakers' => "Erika Beispiel | Referentin\nMax Muster | Moderation",
    'capacity' => 500, 'max_persons' => 3, 'price_cents' => 0, 'price_note' => 'inklusive Getränk'] + $times;

Db::pdo()->beginTransaction();
$id = Db::insert('event_types', [
    'slug' => 'demo-veranstaltung', 'user_id' => (int) $user['id'], 'kind' => 'event', 'title' => 'Beispiel-Infoabend',
    'intro' => "An diesem Abend stellen wir das Thema vor und beantworten Ihre Fragen.\n\nDie Teilnahme ist kostenfrei, um Anmeldung wird gebeten.",
    'location' => Event::venueText($event), 'duration' => 120, 'interval' => 120, 'buffer' => 0, 'lead_time' => 0, 'seats' => 500, 'cancel_hours' => 0,
    'notification' => '', 'confirmation' => 'Bitte bringen Sie gute Laune mit.', 'active' => 1, 'created' => time(),
]);
Db::insert('events', ['event_type_id' => $id] + $event);
foreach ([
    ['select', 'Was beschreibt Ihr Interesse am besten?', "Ich möchte mich informieren\nIch habe eine konkrete Frage\nSonstiges", 1, ''],
    ['tel', 'Telefonnummer', '', 0, 'Für kurzfristige Änderungen.'],
] as $i => [$type, $label, $options, $required, $note]) {
    Db::insert('fields', ['event_type_id' => $id, 'sort_order' => ($i + 1) * 10, 'step' => 'data', 'type' => $type,
        'label' => $label, 'options' => $options, 'required' => $required, 'note' => $note]);
}
Db::pdo()->commit();
echo 'Veranstaltung „demo-veranstaltung“ angelegt: ' . $day->format('d.m.Y') . ", 19:00 Uhr\n";
