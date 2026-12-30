<?php
declare(strict_types=1);

// Szenario Online-Zahlung: Stripe nachgebildet über Http::$transport, sevDesk über die eingebaute Simulation.
// Wird von tests/run.php in einem eigenen Prozess gestartet (braucht pdo_sqlite). Ausgabe: eine Zeile je Fehler.

$tmp = sys_get_temp_dir() . '/pb-pay-' . bin2hex(random_bytes(4));
mkdir($tmp);
$webhookSecret = 'whsec_' . str_repeat('t', 24);
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'secret_key' => 'x', 'data_dir' => $tmp, 'base_url' => 'https://termine.example.invalid',
    'payments' => ['stripe_key' => 'rk_test_' . str_repeat('a', 24), 'stripe_webhook_secret' => $webhookSecret,
        'stripe_api_url' => 'https://stripe.test/v1', 'sevdesk_api_url' => 'simulation'],
], true) . ';');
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
        echo "✗ Zahlung: $name\n  erwartet: " . var_export($expected, true) . "\n  erhalten: " . var_export($actual, true) . "\n";
    }
}

// --- Stripe-Nachbildung
$stripe = ['sessions' => [], 'refunds' => [], 'calls' => []];
Http::$transport = function (string $method, string $url, array $headers, ?string $body) use (&$stripe): array {
    $path = substr((string) parse_url($url, PHP_URL_PATH), strlen('/v1'));
    parse_str((string) $body, $params);
    $stripe['calls'][] = [$method, $path, $params, $headers];
    if (($headers['Stripe-Version'] ?? '') !== Stripe::API_VERSION || !str_starts_with($headers['Authorization'] ?? '', 'Bearer rk_test_')) {
        return [401, '{"error":{"message":"Kopfzeilen fehlen"}}'];
    }
    if ($method === 'POST' && $path === '/checkout/sessions') {
        $id = 'cs_test_' . str_pad((string) (count($stripe['sessions']) + 1), 12, '0', STR_PAD_LEFT);
        $stripe['sessions'][$id] = ['id' => $id, 'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
            'url' => "https://checkout.stripe.com/c/pay/$id", 'amount_total' => (int) $params['line_items'][0]['price_data']['unit_amount'] * (int) $params['line_items'][0]['quantity'],
            'client_reference_id' => $params['client_reference_id'], 'metadata' => $params['metadata']];
        return [200, json_encode($stripe['sessions'][$id])];
    }
    if (preg_match('~^/checkout/sessions/(cs_\w+)(/expire)?$~', $path, $m)) {
        if (!isset($stripe['sessions'][$m[1]])) {
            return [404, '{"error":{"message":"No such session"}}'];
        }
        if (($m[2] ?? '') === '/expire') {
            if ($stripe['sessions'][$m[1]]['status'] !== 'open') {
                return [400, '{"error":{"message":"Session is not open"}}'];
            }
            $stripe['sessions'][$m[1]]['status'] = 'expired';
        }
        return [200, json_encode($stripe['sessions'][$m[1]])];
    }
    if ($method === 'POST' && $path === '/refunds') {
        $stripe['refunds'][] = ['intent' => $params['payment_intent'], 'amount' => (int) $params['amount'], 'key' => $headers['Idempotency-Key'] ?? ''];
        return [200, json_encode(['id' => 're_' . count($stripe['refunds']), 'status' => 'succeeded'])];
    }
    return [404, '{"error":{"message":"unbekannt"}}'];
};
$pay = function (string $sessionId) use (&$stripe): array {
    $stripe['sessions'][$sessionId]['status'] = 'complete';
    $stripe['sessions'][$sessionId]['payment_status'] = 'paid';
    $stripe['sessions'][$sessionId]['payment_intent'] = 'pi_' . substr($sessionId, -6);
    return $stripe['sessions'][$sessionId];
};
$webhook = function (string $id, string $type, array $object) use ($webhookSecret): string {
    $payload = json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $object]]);
    $ok = Stripe::verifySignature($payload, Stripe::signatureHeader($payload, $webhookSecret, time()), $webhookSecret);
    return $ok ? Payments::handleWebhook(json_decode($payload, true)) : 'Signatur ungültig';
};

// --- Veranstaltung: 25 € pro Person, 3 Plätze, kostenfreie Absage bis zum Vortag
$user = Db::insert('users', ['username' => 'p@example.invalid', 'name' => 'Planerin', 'email' => 'p@example.invalid', 'created' => time()]);
$start = time() + 7 * 86400;
$id = Db::insert('event_types', ['slug' => 'seminar-bezahlt', 'title' => 'Seminar Bezahlt', 'intro' => '', 'location' => 'Saal',
    'duration' => 120, 'interval' => 120, 'seats' => 3, 'cancel_hours' => Booking::CANCEL_DAY_BEFORE, 'active' => 1, 'kind' => 'event', 'user_id' => $user, 'created' => time()]);
Db::insert('events', ['event_type_id' => $id, 'status' => 'published', 'start' => $start, 'end' => $start + 7200, 'capacity' => 3, 'max_persons' => 3,
    'price_cents' => 2500, 'updated' => time()]);
$eventType = Booking::eventType($id);
$event = Event::load($id);
$billing = Payments::billingFrom(['street' => 'Weg 1', 'postal_code' => '83607', 'city' => 'Holzkirchen']);

check('Modul aktiv, Testmodus, Zahlung nötig', [Payments::active(), Payments::testMode(), Payments::requiredFor($event), Payments::invoicesActive()], [true, true, true, true]);
check('kostenlose Veranstaltung braucht keine Zahlung', Payments::requiredFor(['price_cents' => 0] + $event), false);

// 1. Anmeldung reserviert 2 Plätze, keine Mail vor der Zahlung
$b1 = Event::register($eventType, 'Anna Muster', 'anna@example.invalid', 2, [], true);
check('Reservierung: Status und Belegung', [$b1['status'], Event::taken($id)], ['pending_payment', 2]);
check('vor der Zahlung keine Mail', count(glob("$tmp/mails/*.eml") ?: []), 0);
$url = Payments::start($b1, $eventType, $event, $billing);
$p1 = Payments::forBooking((int) $b1['id']);
$create = $stripe['calls'][0];
check('Checkout: Weiterleitung zu Stripe', str_starts_with($url, 'https://checkout.stripe.com/'), true);
check('Checkout: Betrag, Menge, Zuordnung', [$create[2]['line_items'][0]['price_data']['unit_amount'], $create[2]['line_items'][0]['quantity'], $create[2]['client_reference_id'], $p1['amount_cents']],
    ['2500', '2', (string) $b1['id'], 5000]);
check('Checkout: Rückkehr-Adressen und Idempotenz', [str_contains($create[2]['success_url'], '?paid={CHECKOUT_SESSION_ID}'), str_contains($create[2]['cancel_url'], '?abort='), str_starts_with($create[3]['Idempotency-Key'] ?? '', 'planbar-session-')],
    [true, true, true]);
check('reservierte Plätze zählen: 2 weitere passen nicht', (function () use ($eventType) {
    try {
        Event::register($eventType, 'Bert', 'bert@example.invalid', 2, [], true);
        return 'ok';
    } catch (RegistrationNotPossible $e) {
        return $e->getMessage();
    }
})(), 'Es ist nur noch 1 Platz frei.');

// 2. Webhook: bezahlt → bestätigt, Mails, Rechnung in sevDesk (Simulation)
check('Webhook mit falscher Signatur abgelehnt', Stripe::verifySignature('{}', Stripe::signatureHeader('{}', 'whsec_falsch', time()), $webhookSecret), false);
check('Webhook zu alt abgelehnt', Stripe::verifySignature('{}', Stripe::signatureHeader('{}', $webhookSecret, time() - 600), $webhookSecret), false);
check('Webhook bezahlt verarbeitet', $webhook('evt_1', 'checkout.session.completed', $pay($p1['stripe_session'])), 'verarbeitet');
check('Webhook doppelt ignoriert', $webhook('evt_1', 'checkout.session.completed', $stripe['sessions'][$p1['stripe_session']]), 'doppelt');
$p1 = Payments::forBooking((int) $b1['id']);
check('nach Zahlung: Buchung bestätigt, Zahlung bezahlt', [Db::value('SELECT status FROM bookings WHERE id = ?', [(int) $b1['id']]), $p1['status'], $p1['stripe_payment_intent']],
    ['confirmed', 'paid', 'pi_' . substr($p1['stripe_session'], -6)]);
check('Rechnung: alle Schritte erledigt, Nummer vergeben', [$p1['invoice_step'], str_starts_with($p1['invoice_number'], 'RE-SIM-'), $p1['job_error']], ['done', true, '']);
$sim = SevdeskSimulation::state();
$invoice = $sim['invoices'][$p1['sevdesk_invoice']] ?? [];
check('Rechnung: als bezahlt gebucht', [$invoice['status'] ?? null, $sim['bookings'][0]['amount'] ?? null], [1000, 50]);
check('Rechnung: Position 2 × 25 €, Leistungsdatum = Rechnungsdatum, brutto', [
    $invoice['data']['invoicePosSave'][0]['quantity'] ?? null, (float) ($invoice['data']['invoicePosSave'][0]['price'] ?? 0),
    ($invoice['data']['invoice']['deliveryDate'] ?? 'a') === ($invoice['data']['invoice']['invoiceDate'] ?? 'b'), $invoice['data']['invoice']['showNet'] ?? null,
], [2, 25.0, true, '0']);
check('Rechnung: Anschrift aus der Anmeldung', $invoice['data']['invoice']['address'] ?? '', "Anna Muster\nWeg 1\n83607 Holzkirchen");
check('Rechnung: Kontakt als Person', [$sim['contacts'][$p1['sevdesk_contact']]['surename'] ?? null, $sim['contacts'][$p1['sevdesk_contact']]['familyname'] ?? null], ['Anna', 'Muster']);

$mails = fn () => array_map(fn ($f) => quoted_printable_decode((string) file_get_contents($f)), glob("$tmp/mails/*.eml") ?: []);
$with = fn (string ...$texts) => count(array_filter($mails(), fn ($m) => !array_filter($texts, fn ($t) => !str_contains($m, $t))));
check('Bestätigung mit Zahlungshinweis', $with('vielen Dank für Ihre Anmeldung', 'Bezahlt: 50 € per Online-Zahlung', 'Ihre Rechnung erhalten Sie in einer eigenen E-Mail'), 1);
check('Rechnungs-Mail aus sevDesk (Simulation)', $with('Ihre Rechnung: Seminar Bezahlt', 'Der Betrag ist bereits bezahlt'), 1);

// 3. Abbruch auf der Zahlseite gibt den Platz frei
$b2 = Event::register($eventType, 'Bert Beispiel', 'bert@example.invalid', 1, [], true);
Payments::start($b2, $eventType, $event, $billing);
check('Abbruch: vorher 3 belegt', Event::taken($id), 3);
$p2 = Payments::abort(Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $b2['id']]));
check('Abbruch: Sitzung beendet, Platz frei', [$p2['status'], Db::value('SELECT status FROM bookings WHERE id = ?', [(int) $b2['id']]), Event::taken($id)], ['expired', 'expired', 2]);

// 4. Bezahlt nach dem Abbruch (zweiter Tab), Platz noch frei → doch bestätigt
$sid2 = $p2['stripe_session'];
$stripe['sessions'][$sid2]['status'] = 'open';
check('spät bezahlt, Platz frei: bestätigt', [$webhook('evt_2', 'checkout.session.completed', $pay($sid2)), Db::value('SELECT status FROM bookings WHERE id = ?', [(int) $b2['id']])], ['verarbeitet', 'confirmed']);

// 5. Abgleich im Hintergrund: abgelaufene Reservierung ohne Webhook wird freigegeben
$b3 = Db::insert('bookings', ['event_type_id' => $id, 'start' => $start, 'end' => $start + 7200, 'name' => 'C', 'email' => 'c@example.invalid', 'uid' => 'u3@planbar',
    'token' => 't3', 'status' => 'pending_payment', 'calendar_status' => 'off', 'persons' => 1, 'created' => time()]);
Db::execute("UPDATE bookings SET status = 'cancelled' WHERE id = ?", [(int) $b2['id']]); // Platz für den Test frei machen
Payments::start(Db::one('SELECT * FROM bookings WHERE id = ?', [$b3]), $eventType, $event, $billing);
Db::execute('UPDATE payments SET expires = ? WHERE booking_id = ?', [time() - 1000, $b3]);
$count = Payments::work();
check('Abgleich: Reservierung freigegeben', [Db::value('SELECT status FROM bookings WHERE id = ?', [$b3]), Payments::forBooking($b3)['status'], $count['abgeglichen']], ['expired', 'expired', 1]);

// 6. Absage durch den Kunden innerhalb der Frist: volle Erstattung, Gutschrift mit negativer Rückbuchung
Booking::cancel(Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $b1['id']]), $eventType, false);
$p1 = Payments::forBooking((int) $b1['id']);
check('Erstattung bei Stripe über den vollen Betrag', [$stripe['refunds'][0]['amount'] ?? null, $stripe['refunds'][0]['intent'] ?? null, str_starts_with($stripe['refunds'][0]['key'] ?? '', 'planbar-refund-')],
    [5000, $p1['stripe_payment_intent'], true]);
check('Gutschrift: erstellt, versendet, gebucht', [$p1['status'], $p1['refund_cents'], $p1['credit_step'], str_starts_with($p1['credit_note_number'], 'GU-SIM-')], ['refunded', 5000, 'done', true]);
$sim = SevdeskSimulation::state();
check('Gutschrift: Rückzahlung negativ gebucht', [end($sim['bookings'])['amount'] ?? null, $sim['credit_notes'][$p1['sevdesk_credit_note']]['status'] ?? null], [-50, 1000]);
check('Storno-Mail mit Erstattungshinweis', $with('wie gewünscht storniert', 'Den Betrag von 50 € erstatten wir'), 1);
check('Gutschrift-Mail aus sevDesk (Simulation)', $with('Ihre Gutschrift: Seminar Bezahlt'), 1);
check('Platz nach Absage frei', Event::taken($id), 0);

// 7. Absage durch die Planerin ohne Erstattung
$b4 = Event::register($eventType, 'Dora Test', 'dora@example.invalid', 1, [], true);
Payments::start($b4, $eventType, $event, $billing);
$p4 = Payments::forBooking((int) $b4['id']);
$webhook('evt_4', 'checkout.session.completed', $pay($p4['stripe_session']));
Booking::cancel(Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $b4['id']]), $eventType, true, true, '', false);
check('Absage ohne Erstattung: bleibt bezahlt, keine Erstattung', [Payments::forBooking((int) $b4['id'])['status'], count($stripe['refunds'])], ['paid', 1]);

// 8. Danke-Seite fragt Stripe selbst (ohne Webhook)
$b5 = Event::register($eventType, 'Emil Test', 'emil@example.invalid', 1, [], true);
Payments::start($b5, $eventType, $event, Payments::billingFrom(['company' => 'Muster GmbH', 'vat_id' => 'DE123456789', 'street' => 'Allee 2', 'postal_code' => '80331', 'city' => 'München']));
$sid5 = Payments::forBooking((int) $b5['id'])['stripe_session'];
$pay($sid5);
check('Danke-Seite bestätigt ohne Webhook', [Payments::confirmFromReturn($sid5)['status'] ?? null, Db::value('SELECT status FROM bookings WHERE id = ?', [(int) $b5['id']])], ['paid', 'confirmed']);
$p5 = Payments::forBooking((int) $b5['id']);
$sim = SevdeskSimulation::state();
check('Firmenkunde: Kontakt als Firma mit USt-IdNr.', [$sim['contacts'][$p5['sevdesk_contact']]['name'] ?? null, $sim['contacts'][$p5['sevdesk_contact']]['vatNumber'] ?? null], ['Muster GmbH', 'DE123456789']);
check('Firmenkunde: USt-IdNr. im Fußtext', str_contains($sim['invoices'][$p5['sevdesk_invoice']]['data']['invoice']['footText'] ?? '', 'DE123456789'), true);

// 9. Absage der ganzen Veranstaltung erstattet alle bezahlten Anmeldungen
Event::cancelEvent($eventType);
check('Absage Veranstaltung: Erstattung', [Payments::forBooking((int) $b5['id'])['status'], count($stripe['refunds'])], ['refunded', 2]);

// 10. Fehler in sevDesk: neuer Versuch später, Kontakt wird neu angelegt, wenn er in sevDesk fehlt
Db::execute("UPDATE events SET status = 'published' WHERE event_type_id = ?", [$id]);
$b6 = Event::register(Booking::eventType($id), 'Fritz Fehler', 'fritz@example.invalid', 1, [], true);
Payments::start($b6, $eventType, $event, $billing);
$p6 = Payments::forBooking((int) $b6['id']);
Db::execute('INSERT OR REPLACE INTO sevdesk_contacts (lookup, contact_id, created) VALUES (?, ?, ?)', ['fritz@example.invalid||weg 1', '999999', time()]);
$webhook('evt_6', 'checkout.session.completed', $pay($p6['stripe_session']));
$p6 = Payments::forBooking((int) $b6['id']);
check('Fehler: Kontakt fehlt in sevDesk → Fehler vermerkt, Zuordnung gelöscht', [$p6['invoice_step'], $p6['job_attempts'], str_contains($p6['job_error'], 'Kontakt'), Db::value("SELECT COUNT(*) FROM sevdesk_contacts WHERE contact_id = '999999'")],
    ['', 1, true, 0]);
Payments::retry((int) $p6['id']);
check('Fehler: erneuter Versuch klappt', [Payments::forBooking((int) $b6['id'])['invoice_step'], Payments::forBooking((int) $b6['id'])['job_error']], ['done', '']);

// 11. Nutzerverwaltung: Schlüssel nie im Klartext, Server-Werte gesperrt, Simulation sichtbar
require __DIR__ . '/../src/admin_payments.php';
$admin = admin_payments_html();
check('Einstellungsseite: Schlüssel nur maskiert, gesperrt, Testmodus', [
    str_contains($admin, 'rk_test_' . str_repeat('a', 24)), str_contains($admin, 'rk_test_…aaaa'), str_contains($admin, 'aus der Server-Konfiguration'),
    str_contains($admin, 'Testmodus'), str_contains($admin, 'Simulation'), str_contains($admin, $webhookSecret),
], [false, true, true, true, true, false]);
check('Schlüssel prüfen: öffentlicher Schlüssel abgelehnt', admin_payments_check('stripe_key', 'pk_test_' . str_repeat('a', 24))[0], 'fehler');
check('Schlüssel prüfen: sevDesk-Token im falschen Format', admin_payments_check('sevdesk_token', 'xyz')[0], 'fehler');

exit($errors === 0 ? 0 : 1);
