<?php
declare(strict_types=1);

/**
 * Gästeliste einer Veranstaltung als eigene, druckfertige Seite (A4 hoch). „Drucken / als PDF speichern“ nutzt den
 * Druckdialog des Browsers, deshalb braucht es keine PDF-Bibliothek. Nur bestätigte Anmeldungen, nach Name sortiert,
 * mit Spalte zum Abhaken am Einlass.
 */
function guest_list_page(int $eventTypeId, int $userId): void
{
    $eventType = Db::one("SELECT * FROM event_types WHERE id = ? AND user_id = ? AND kind = 'event'", [$eventTypeId, $userId]);
    $event = $eventType ? Event::load($eventTypeId) : null;
    if (!$eventType || !$event) {
        http_response_code(404);
        admin_page('Nicht gefunden', '<p>Veranstaltung nicht gefunden.</p>', 'event_types');
        return;
    }
    $list = Db::all("SELECT * FROM bookings WHERE event_type_id = ? AND status = 'confirmed' ORDER BY name COLLATE NOCASE, id", [$eventTypeId]);
    $persons = array_sum(array_map(fn ($b) => (int) $b['persons'], $list));
    $columns = [];
    foreach ($list as $b) {
        foreach (Booking::answers($b) as [$label]) {
            $columns[$label] = true;
        }
    }
    $columns = array_keys($columns);

    $rows = '';
    foreach ($list as $i => $b) {
        $answers = [];
        foreach (Booking::answers($b) as [$label, $value]) {
            $answers[$label] = $value;
        }
        $rows .= '<tr><td class="nr">' . ($i + 1) . '</td><td><strong>' . e($b['name']) . '</strong><br><span class="klein">' . e($b['email']) . '</span></td>'
            . '<td class="zahl">' . (int) $b['persons'] . '</td>';
        foreach ($columns as $c) {
            $rows .= '<td>' . nl2br(e(($answers[$c] ?? '') !== '' ? $answers[$c] : '–')) . '</td>';
        }
        $rows .= '<td class="haken"><span class="kasten"></span></td></tr>';
    }

    $title = 'Gästeliste ' . $eventType['title'];
    $start = (int) $event['start'];
    $venue = Event::venueText($event);
    header('Cache-Control: no-store');
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="<?= e(asset('guest-list.css')) ?>">
<script src="<?= e(asset('admin.js')) ?>" defer></script>
</head>
<body class="gaesteliste">
<div class="bedienung">
<a class="knopf" href="?s=bookings&amp;event_type=<?= $eventTypeId ?>&amp;filter=all">← Zurück zu den Teilnehmern</a>
<button type="button" class="knopf primaer" data-drucken>Drucken / als PDF speichern</button>
</div>
<header>
<h1><?= e($eventType['title']) ?></h1>
<p><?= e(date_long($start)) ?>, <?= e(timeOfDay($start)) ?>–<?= e(timeOfDay((int) $event['end'])) ?> Uhr<?= $venue !== '' ? ' · ' . e($venue) : '' ?></p>
<p class="summe"><?= count($list) ?> Anmeldung<?= count($list) === 1 ? '' : 'en' ?> · <?= $persons ?> Person<?= $persons === 1 ? '' : 'en' ?> · <?= (int) $event['capacity'] ?> Plätze<?= $event['status'] === 'cancelled' ? ' · <strong>Veranstaltung abgesagt</strong>' : '' ?></p>
</header>
<?php if (!$list): ?>
<p>Noch keine bestätigten Anmeldungen.</p>
<?php else: ?>
<table>
<thead><tr><th class="nr">Nr.</th><th>Name</th><th class="zahl">Pers.</th><?php foreach ($columns as $c): ?><th><?= e($c) ?></th><?php endforeach ?><th class="haken">Da</th></tr></thead>
<tbody><?= $rows ?></tbody>
</table>
<?php endif ?>
<footer>Stand <?= e(date('d.m.Y H:i')) ?> Uhr</footer>
</body>
</html>
<?php
}
