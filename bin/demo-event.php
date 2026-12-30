<?php
declare(strict_types=1);

// Legt die Beispiel-Veranstaltungen „demo-veranstaltung“ (kostenfrei) und „demo-seminar“ (25 €, Online-Zahlung, sofern eingerichtet)
// an (Staging/Test) oder schiebt sie in die Zukunft, wenn sie vorbei sind. Gehört dem Demo-Mitarbeiter aus bin/demo.php. Aufruf: php bin/demo-event.php

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$user = User::byUsername('demo@example.invalid');
if (!$user) {
    fwrite(STDERR, "Demo-Mitarbeiter fehlt, zuerst php bin/demo.php ausführen.\n");
    exit(1);
}
$demos = [
    'demo-veranstaltung' => ['days' => 21, 'title' => 'Beispiel-Infoabend', 'category' => 'Infoabend', 'price_cents' => 0, 'cancel_hours' => 0,
        'subtitle' => 'Beispiel für eine Veranstaltung mit Anmeldung',
        'intro' => "An diesem Abend stellen wir das Thema vor und beantworten Ihre Fragen.\n\nDie Teilnahme ist kostenfrei, um Anmeldung wird gebeten.",
        'price_note' => 'inklusive Getränk'],
    'demo-seminar' => ['days' => 28, 'title' => 'Beispiel-Seminar mit Online-Zahlung', 'category' => 'Seminar', 'price_cents' => 2500,
        'cancel_hours' => Booking::CANCEL_DAY_BEFORE, 'subtitle' => 'Beispiel für eine kostenpflichtige Veranstaltung',
        'intro' => "Ein Seminar zum Ausprobieren der Online-Zahlung. Auf Staging läuft Stripe im Testmodus, es wird nichts abgebucht.\n\n"
            . 'Testkarte: 4242 4242 4242 4242, beliebiges künftiges Ablaufdatum, beliebige Prüfziffer.',
        'price_note' => 'inklusive Unterlagen'],
];

foreach ($demos as $slug => $d) {
    $day = (new DateTimeImmutable('today', tz()))->modify('+' . $d['days'] . ' days');
    $start = $day->setTime(19, 0)->getTimestamp();
    $times = ['start' => $start, 'end' => $start + 2 * 3600, 'doors_open' => $start - 15 * 60, 'updated' => time()];

    $id = (int) Db::value('SELECT id FROM event_types WHERE slug = ?', [$slug]);
    if ($id > 0) {
        if ((int) Db::value('SELECT end FROM events WHERE event_type_id = ?', [$id]) < time()) {
            Db::execute("UPDATE events SET start = ?, end = ?, doors_open = ?, updated = ?, status = 'published' WHERE event_type_id = ?", [...array_values($times), $id]);
            Db::execute("UPDATE bookings SET start = ?, end = ? WHERE event_type_id = ? AND status IN ('confirmed', 'pending_payment')", [$times['start'], $times['end'], $id]);
            echo "Veranstaltung „{$slug}“ auf " . $day->format('d.m.Y') . " verschoben.\n";
        } else {
            echo "Veranstaltung „{$slug}“ existiert bereits.\n";
        }
        continue;
    }

    $event = ['status' => 'published', 'category' => $d['category'], 'subtitle' => $d['subtitle'],
        'summary' => 'Diese Veranstaltung ist ein Beispiel für Test und Vorführung.',
        'audience' => 'Alle, die die Anmeldung ausprobieren möchten.', 'venue' => 'Gemeindesaal', 'street' => 'Musterweg 1',
        'postal_code' => '12345', 'city' => 'Musterstadt', 'venue_note' => 'Parkplätze im Hof. Der Saal ist ebenerdig erreichbar.',
        'agenda' => "18:45 Einlass\n19:00 Begrüßung\n19:15 Vortrag\n20:30 Ihre Fragen", 'speakers' => "Erika Beispiel | Referentin\nMax Muster | Moderation",
        'capacity' => 500, 'max_persons' => 3, 'price_cents' => $d['price_cents'], 'price_note' => $d['price_note']] + $times;

    Db::pdo()->beginTransaction();
    $id = Db::insert('event_types', [
        'slug' => $slug, 'user_id' => (int) $user['id'], 'kind' => 'event', 'title' => $d['title'], 'intro' => $d['intro'],
        'location' => Event::venueText($event), 'duration' => 120, 'interval' => 120, 'buffer' => 0, 'lead_time' => 0, 'seats' => 500, 'cancel_hours' => $d['cancel_hours'],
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
    echo "Veranstaltung „{$slug}“ angelegt: " . $day->format('d.m.Y') . ", 19:00 Uhr\n";
}
