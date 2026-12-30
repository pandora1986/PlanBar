<?php
declare(strict_types=1);

/* Absage eines Termins über den Link aus der Bestätigungsmail: storno.php?t=<token> */

require __DIR__ . '/../src/bootstrap.php';
security_header(false);

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$booking = $token !== '' ? Db::one('SELECT * FROM bookings WHERE token = ?', [$token]) : null;
$eventType = $booking ? Booking::eventType((int) $booking['event_type_id']) : null;
if ($eventType) {
    Templates::forEventType($eventType);
}

if (!$booking || !$eventType) {
    http_response_code(404);
    page('Termin nicht gefunden', '<h1>Termin nicht gefunden</h1><p>Der Link ist ungültig. Bitte prüfen Sie, ob Sie ihn vollständig aus der E-Mail übernommen haben.</p>');
    exit;
}

$isEvent = ($eventType['kind'] ?? 'appointment') === 'event';
$words = $isEvent
    ? ['subject' => 'Veranstaltung', 'what' => 'Teilnahme', 'yours' => 'Ihre Teilnahme', 'new' => 'Zur Veranstaltung']
    : ['subject' => 'Anliegen', 'what' => 'Termin', 'yours' => 'Ihr Termin', 'new' => 'Neuen Termin buchen'];
$details = '<dl class="summary"><dt>' . $words['subject'] . '</dt><dd>' . e($eventType['title']) . '</dd>'
    . '<dt>Termin</dt><dd>' . e(slot_text((int) $booking['start'], (int) $booking['end'])) . '</dd>'
    . ($isEvent && (int) $booking['persons'] > 1 ? '<dt>Personen</dt><dd>' . (int) $booking['persons'] . '</dd>' : '')
    . '<dt>Name</dt><dd>' . e($booking['name']) . '</dd></dl>';
$new = (int) $eventType['active'] === 1 ? '<div class="actions left"><a class="btn" href="' . e(event_type_url($eventType)) . '">' . $words['new'] . '</a></div>' : '';

if ($booking['status'] !== 'confirmed') {
    page($words['what'] . ' abgesagt', '<h1>' . ($isEvent ? 'Diese Anmeldung ist bereits storniert' : 'Dieser Termin ist bereits abgesagt') . '</h1>' . $details . $new);
    exit;
}

if (!Booking::cancelPossible($booking, $eventType)) {
    page('Absage nicht möglich', '<h1>Online-Absage nicht mehr möglich</h1>' . $details
        . '<p>' . (($d = Booking::cancelDeadline($booking, $eventType)) !== null
            ? 'Die Frist für die Online-Absage ist am ' . e(date_short($d - 1)) . ' um ' . e(timeOfDay($d - 1)) . ' Uhr abgelaufen. '
            : '')
        . 'Bitte melden Sie sich direkt bei uns, falls Sie ' . ($isEvent ? 'nicht teilnehmen' : 'den Termin nicht wahrnehmen') . ' können.</p>' . paragraph(setting('contact_note')));
    exit;
}

$payment = Payments::forBooking((int) $booking['id']);
$paid = $payment && $payment['status'] === 'paid';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['confirm'] ?? '') === '1') {
    Booking::cancel($booking, $eventType, false);
    $payment = $paid ? Payments::forBooking((int) $booking['id']) : null;
    page($words['what'] . ' abgesagt', '<div class="success-icon" aria-hidden="true">✓</div><h1>' . $words['yours'] . ' wurde abgesagt</h1>' . $details
        . ($payment ? ($payment['status'] === 'refunded'
            ? '<p>Den Betrag von ' . e(Event::priceText((int) $payment['refund_cents'])) . ' erstatten wir auf Ihr ursprüngliches Zahlungsmittel. Das kann einige Tage dauern.</p>'
            : '<p>Die Erstattung konnte nicht automatisch ausgelöst werden. Wir kümmern uns darum und melden uns bei Ihnen.</p>') : '')
        . '<p>Sie erhalten eine Bestätigung per E-Mail.</p>' . $new);
    exit;
}

page($words['what'] . ' absagen', '<h1>' . $words['what'] . ' absagen</h1>' . $details
    . '<form method="post" action="storno.php"><input type="hidden" name="t" value="' . e($token) . '">'
    . '<input type="hidden" name="confirm" value="1">'
    . ($paid ? '<p>Der bezahlte Betrag von ' . e(Event::priceText((int) $payment['amount_cents'])) . ' wird vollständig erstattet.</p>' : '')
    . '<div class="actions left"><button type="submit" class="btn danger">' . $words['what'] . ' verbindlich absagen</button></div></form>');
