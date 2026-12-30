<?php
declare(strict_types=1);

/**
 * Zusatzmodul Online-Zahlung (Stripe) mit Rechnung aus sevDesk für Veranstaltungen.
 * Konzept: docs/konzept-eventbuchung-stripe-sevdesk.md
 *
 * Ablauf: Anmeldung → Buchung 'pending_payment' (Plätze reserviert) + payments 'open' → Stripe Checkout →
 * Webhook bzw. Danke-Seite bzw. Abgleich (bin/worker.php) → Buchung 'confirmed', payments 'paid', Bestätigungsmails →
 * Auftrag Rechnung (sevDesk: Kontakt, Entwurf, Versand, als bezahlt buchen). Absage mit Erstattung → payments 'refunded'
 * → Auftrag Gutschrift (cancelInvoice, Versand, Rückzahlung buchen).
 *
 * Zugangsdaten: aus config.php bzw. Umgebung (payments.*, Vorrang) oder verschlüsselt aus der Nutzerverwaltung.
 */
final class Payments
{
    /** Gültigkeit einer Checkout-Sitzung (Stripe-Minimum: 30 Minuten) */
    public const SESSION_MINUTES = 30;
    public const SECRETS = [
        'stripe_key' => 'Stripe-Schlüssel',
        'stripe_webhook_secret' => 'Stripe-Webhook-Geheimnis',
        'sevdesk_token' => 'sevDesk-Token',
    ];
    public const OPTIONS = ['sevdesk_payment_method', 'sevdesk_check_account', 'sevdesk_user', 'tax_rate'];
    public const TAX_RATES = [19, 7];
    private const MAX_ATTEMPTS = 8;

    // ------------------------------------------------------------ Einstellungen

    /** Wert aus der Server-Konfiguration (config.php / Umgebung), leer = nicht gesetzt. */
    public static function fromServer(string $name): string
    {
        return trim((string) (config()['payments'][$name] ?? ''));
    }

    public static function secret(string $name): string
    {
        $server = self::fromServer($name);
        if ($server !== '') {
            return $server;
        }
        $stored = setting('pay_' . $name);
        if ($stored === '') {
            return '';
        }
        try {
            return User::decrypt($stored);
        } catch (Throwable $e) {
            log_error("Zahlung: $name lässt sich nicht entschlüsseln: " . $e->getMessage());
            return '';
        }
    }

    public static function saveSecret(string $name, string $value): void
    {
        set_setting('pay_' . $name, $value === '' ? '' : User::encrypt($value));
        set_setting('pay_' . $name . '_info', $value === '' ? '' : self::mask($value) . '|' . time());
        log_error("Zahlung: " . self::SECRETS[$name] . ($value === '' ? ' entfernt' : ' gespeichert (' . self::mask($value) . ')') . ' von ' . ($_SESSION['display_name'] ?? 'CLI'));
    }

    /** „rk_live_…a1B2“ */
    public static function mask(string $value): string
    {
        preg_match('/^((?:sk|rk|whsec)_(?:test_|live_)?)/', $value, $m);
        return ($m[1] ?? '') . '…' . substr($value, -4);
    }

    public static function option(string $name): string
    {
        $server = self::fromServer($name);
        if ($server !== '') {
            return $server;
        }
        if (self::invoiceSimulation() && $name !== 'tax_rate') {
            return '1'; // IDs der Simulation
        }
        $v = setting('pay_' . $name);
        return $name === 'tax_rate' && $v === '' ? '19' : $v;
    }

    public static function stripe(): ?Stripe
    {
        $key = self::secret('stripe_key');
        return $key === '' ? null : new Stripe($key, self::fromServer('stripe_api_url') ?: 'https://api.stripe.com/v1');
    }

    public static function sevdeskSimulation(): bool
    {
        return self::fromServer('sevdesk_api_url') === Sevdesk::SIMULATION;
    }

    /**
     * Rechnungen nur simulieren: per Konfiguration (Tests, Staging) und immer im Stripe-Testmodus,
     * damit Testzahlungen keine echten Rechnungen in der Buchhaltung erzeugen.
     */
    public static function invoiceSimulation(): bool
    {
        return self::sevdeskSimulation() || (self::active() && self::testMode() && self::secret('sevdesk_token') !== '');
    }

    /** sevDesk für Rechnungen und Gutschriften (im Testmodus die Simulation). */
    public static function sevdesk(): ?Sevdesk
    {
        return self::invoiceSimulation() ? new Sevdesk('', Sevdesk::SIMULATION) : self::sevdeskAccount();
    }

    /** Das hinterlegte sevDesk-Konto, für die Auswahllisten in der Nutzerverwaltung. */
    public static function sevdeskAccount(): ?Sevdesk
    {
        if (self::sevdeskSimulation()) {
            return new Sevdesk('', Sevdesk::SIMULATION);
        }
        $token = self::secret('sevdesk_token');
        return $token === '' ? null : new Sevdesk($token, self::fromServer('sevdesk_api_url') ?: 'https://my.sevdesk.de/api/v1');
    }

    /** Modul aktiv = Stripe-Schlüssel hinterlegt. Dann gilt für jede Veranstaltung mit Preis: Anmeldung nur mit Zahlung. */
    public static function active(): bool
    {
        return self::secret('stripe_key') !== '';
    }

    public static function testMode(): bool
    {
        return Stripe::isTestKey(self::secret('stripe_key'));
    }

    public static function invoicesActive(): bool
    {
        return self::sevdesk() !== null && self::option('sevdesk_payment_method') !== ''
            && self::option('sevdesk_check_account') !== '' && self::option('sevdesk_user') !== '';
    }

    public static function requiredFor(array $event): bool
    {
        return (int) $event['price_cents'] > 0 && self::active();
    }

    // ------------------------------------------------------------ Rechnungsangaben

    public const BILLING_FIELDS = ['company' => 200, 'vat_id' => 30, 'street' => 200, 'postal_code' => 12, 'city' => 100, 'country' => 60];

    public static function billingFrom(array $input): array
    {
        $b = [];
        foreach (self::BILLING_FIELDS as $k => $max) {
            $b[$k] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($input[$k] ?? ''))), 0, $max);
        }
        $b['country'] = $b['country'] !== '' ? $b['country'] : 'Deutschland';
        return $b;
    }

    /** @return array<string,string> Feld => Fehlermeldung */
    public static function billingErrors(array $b): array
    {
        $errors = [];
        if ($b['street'] === '') {
            $errors['street'] = 'Bitte geben Sie Straße und Hausnummer an.';
        }
        if (!preg_match(Sevdesk::isGermany($b['country']) ? '/^\d{5}$/' : '/^[0-9A-Za-z -]{3,10}$/', $b['postal_code'])) {
            $errors['postal_code'] = 'Bitte geben Sie eine gültige Postleitzahl an.';
        }
        if ($b['city'] === '') {
            $errors['city'] = 'Bitte geben Sie den Ort an.';
        }
        if ($b['vat_id'] !== '' && !preg_match('/^[A-Z]{2}(?=[0-9A-Z]*\d)[0-9A-Z]{2,13}$/', str_replace(' ', '', strtoupper($b['vat_id'])))) {
            $errors['vat_id'] = 'Die USt-IdNr. sieht nicht gültig aus (z. B. DE123456789).';
        }
        return $errors;
    }

    // ------------------------------------------------------------ Zahlung starten, bestätigen, ablaufen lassen

    public static function forBooking(int $bookingId): ?array
    {
        return Db::one('SELECT * FROM payments WHERE booking_id = ?', [$bookingId]);
    }

    /**
     * Legt zur reservierten Buchung die Zahlung und die Checkout-Sitzung an. @return string Adresse der Stripe-Zahlseite
     * Schlägt Stripe fehl, wird die Reservierung freigegeben und die Ausnahme weitergereicht.
     */
    public static function start(array $booking, array $eventType, array $event, array $billing): string
    {
        $stripe = self::stripe() ?? throw new RuntimeException('Online-Zahlung ist nicht eingerichtet.');
        $persons = (int) $booking['persons'];
        $unit = (int) $event['price_cents'];
        $expires = time() + self::SESSION_MINUTES * 60 + 30;
        $paymentId = Db::insert('payments', ['booking_id' => (int) $booking['id'], 'amount_cents' => $unit * $persons, 'status' => 'open',
            'test_mode' => self::testMode() ? 1 : 0, 'expires' => $expires, 'created' => time()] + $billing);
        $url = event_type_url($eventType);
        try {
            $session = $stripe->createSession([
                'booking_id' => (int) $booking['id'], 'uid' => $booking['uid'], 'event_type_id' => (int) $eventType['id'],
                'name' => 'Teilnahme ' . $eventType['title'] . ' am ' . date_short((int) $event['start']),
                'unit_cents' => $unit, 'quantity' => $persons, 'email' => $booking['email'], 'expires' => $expires,
                'success_url' => $url . '?paid={CHECKOUT_SESSION_ID}',
                'cancel_url' => $url . '?abort=' . rawurlencode($booking['token']),
            ]);
        } catch (Throwable $e) {
            Db::update('payments', $paymentId, ['status' => 'failed', 'job_error' => $e->getMessage()]);
            Db::update('bookings', (int) $booking['id'], ['status' => 'expired', 'cancelled' => time()]);
            throw $e;
        }
        Db::update('payments', $paymentId, ['stripe_session' => (string) $session['id']]);
        return (string) $session['url'];
    }

    /**
     * Wertet eine Checkout-Sitzung aus (Webhook, Danke-Seite, Abgleich). @return ?array die Zahlung danach
     */
    public static function applySession(array $session, bool $asyncFailed = false): ?array
    {
        $p = Db::one('SELECT * FROM payments WHERE stripe_session = ?', [(string) ($session['id'] ?? '')]);
        if (!$p) {
            return null;
        }
        if (($session['payment_status'] ?? '') === 'paid') {
            self::markPaid($p, (string) ($session['payment_intent'] ?? ''));
        } elseif ($asyncFailed || ($session['status'] ?? '') === 'expired') {
            self::release($p, $asyncFailed ? 'failed' : 'expired');
        } elseif (($session['status'] ?? '') === 'complete' && $p['status'] === 'open') {
            // Zahlart mit späterer Bestätigung (z. B. Lastschrift): Platz bleibt reserviert, bis Stripe Erfolg oder Fehlschlag meldet
            Db::update('payments', (int) $p['id'], ['status' => 'processing', 'expires' => time() + 14 * 86400]);
        }
        return self::forBooking((int) $p['booking_id']);
    }

    private static function markPaid(array $p, string $intent): void
    {
        $pdo = Db::pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $p = Db::one('SELECT * FROM payments WHERE id = ?', [(int) $p['id']]);
            if (!in_array($p['status'], ['open', 'processing', 'expired', 'failed'], true)) {
                $pdo->exec('COMMIT');
                return; // schon verarbeitet
            }
            $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $p['booking_id']]);
            $overbooked = false;
            if ($booking['status'] !== 'pending_payment') {
                // Reservierung war schon freigegeben (abgebrochen, abgelaufen) und doch bezahlt: nur bestätigen, wenn noch Platz ist
                $event = Event::load((int) $booking['event_type_id']);
                $overbooked = !$event || Event::free($event, Event::taken((int) $booking['event_type_id'])) < (int) $booking['persons'];
            }
            Db::update('payments', (int) $p['id'], ['status' => 'paid', 'paid_at' => time(), 'stripe_payment_intent' => $intent, 'job_next' => 0]);
            Db::update('bookings', (int) $booking['id'], ['status' => 'confirmed', 'cancelled' => null]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $p['booking_id']]);
        $eventType = Booking::eventType((int) $booking['event_type_id']);
        if ($overbooked) {
            log_error("Zahlung {$p['id']}: bezahlt nach Ablauf der Reservierung, Veranstaltung voll – wird erstattet.");
            Booking::cancel($booking, $eventType, true, true, '', true);
            return;
        }
        Booking::sendMails($booking, $eventType, 'new');
        after_response(fn () => self::runJob((int) $p['id']));
    }

    /** Gibt eine nicht bezahlte Reservierung frei. */
    private static function release(array $p, string $status): void
    {
        $n = Db::execute("UPDATE payments SET status = ? WHERE id = ? AND status IN ('open', 'processing')", [$status, (int) $p['id']]);
        if ($n > 0) {
            Db::execute("UPDATE bookings SET status = 'expired', cancelled = ? WHERE id = ? AND status = 'pending_payment'", [time(), (int) $p['booking_id']]);
        }
    }

    /** Kunde bricht auf der Stripe-Seite ab: Sitzung beenden und Platz freigeben, außer Stripe meldet sie als bezahlt. */
    public static function abort(array $booking): ?array
    {
        $p = self::forBooking((int) $booking['id']);
        if (!$p || !in_array($p['status'], ['open'], true) || $p['stripe_session'] === '') {
            return $p;
        }
        $stripe = self::stripe();
        try {
            $session = $stripe ? $stripe->session($p['stripe_session']) : null;
            if ($session && ($session['status'] ?? '') === 'open') {
                $session = $stripe->expire($p['stripe_session']);
            }
            return $session ? self::applySession($session) : $p;
        } catch (Throwable $e) {
            log_error("Zahlung {$p['id']}: Abbruch nicht bei Stripe bestätigt: " . $e->getMessage());
            return $p; // Abgleich im Hintergrund klärt es nach Ablauf
        }
    }

    /** Danke-Seite: Sitzung bei Stripe nachfragen, falls der Webhook noch nicht da war. */
    public static function confirmFromReturn(string $sessionId): ?array
    {
        $stripe = self::stripe();
        if (!$stripe || !preg_match('/^cs_[A-Za-z0-9_]{10,}$/', $sessionId)) {
            return null;
        }
        return self::applySession($stripe->session($sessionId));
    }

    // ------------------------------------------------------------ Webhook

    /** @return string Ergebnis für das Protokoll */
    public static function handleWebhook(array $event): string
    {
        $id = (string) ($event['id'] ?? '');
        $type = (string) ($event['type'] ?? '');
        $object = (array) ($event['data']['object'] ?? []);
        if ($id === '' || Db::execute('INSERT OR IGNORE INTO stripe_events (id, type, received) VALUES (?, ?, ?)', [$id, $type, time()]) === 0) {
            return 'doppelt';
        }
        try {
            return self::dispatch($type, $object);
        } catch (Throwable $e) {
            Db::execute('DELETE FROM stripe_events WHERE id = ?', [$id]); // Stripe wiederholt, dann erneut verarbeiten
            throw $e;
        }
    }

    private static function dispatch(string $type, array $object): string
    {
        switch ($type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
            case 'checkout.session.expired':
                return self::applySession($object) ? 'verarbeitet' : 'fremd';
            case 'checkout.session.async_payment_failed':
                return self::applySession($object, true) ? 'verarbeitet' : 'fremd';
            case 'charge.refunded':
                return self::externalRefund((string) ($object['payment_intent'] ?? ''), (int) ($object['amount_refunded'] ?? 0)) ? 'verarbeitet' : 'fremd';
        }
        return 'ignoriert';
    }

    /** Erstattung, die nicht aus PlanBar kam (Stripe-Dashboard). */
    private static function externalRefund(string $intent, int $cents): bool
    {
        $p = $intent !== '' ? Db::one('SELECT * FROM payments WHERE stripe_payment_intent = ?', [$intent]) : null;
        if (!$p) {
            return false;
        }
        if ($p['status'] === 'paid') {
            $full = $cents >= (int) $p['amount_cents'];
            Db::update('payments', (int) $p['id'], ['status' => 'refunded', 'refund_cents' => $cents, 'refunded_at' => time(),
                'credit_step' => $full ? '' : 'manual', 'job_next' => 0]);
            $p = self::forBooking((int) $p['booking_id']);
            self::notifyOwner($p, 'Erstattung im Stripe-Dashboard', 'Für die Anmeldung wurden im Stripe-Dashboard ' . Event::priceText($cents) . ' erstattet. '
                . ($full ? 'Die Gutschrift in sevDesk legt PlanBar an. Die Anmeldung selbst ist weiterhin bestätigt – bitte bei Bedarf im Terminplaner stornieren (ohne erneute Erstattung).'
                    : 'Das ist eine Teilerstattung: Bitte die Gutschrift in sevDesk von Hand anlegen.'));
            after_response(fn () => self::runJob((int) $p['id']));
        }
        return true;
    }

    // ------------------------------------------------------------ Absage

    /**
     * Wird von Booking::cancel aufgerufen, bevor die Mails rausgehen. Erstattet bei $refund den vollen Betrag.
     * Eine offene Reservierung wird bei Stripe beendet.
     */
    public static function onCancel(array $booking, bool $refund): void
    {
        $p = self::forBooking((int) $booking['id']);
        if (!$p) {
            return;
        }
        if (in_array($p['status'], ['open', 'processing'], true)) {
            self::abort($booking);
            return;
        }
        if ($p['status'] !== 'paid' || !$refund) {
            return;
        }
        try {
            $stripe = self::stripe() ?? throw new RuntimeException('kein Stripe-Schlüssel hinterlegt');
            $stripe->refund($p['stripe_payment_intent'], (int) $p['amount_cents'], 'planbar-refund-' . $p['stripe_session']);
            Db::update('payments', (int) $p['id'], ['status' => 'refunded', 'refund_cents' => (int) $p['amount_cents'], 'refunded_at' => time(), 'job_next' => 0]);
            after_response(fn () => self::runJob((int) $p['id']));
        } catch (Throwable $e) {
            Db::update('payments', (int) $p['id'], ['job_error' => 'Erstattung fehlgeschlagen: ' . $e->getMessage()]);
            log_error("Zahlung {$p['id']}: Erstattung fehlgeschlagen: " . $e->getMessage());
            self::notifyOwner($p, 'Erstattung fehlgeschlagen', 'Die Anmeldung wurde storniert, die Erstattung über Stripe ist aber fehlgeschlagen: '
                . $e->getMessage() . "\n\nBitte im Stripe-Dashboard von Hand erstatten.");
        }
    }

    /** Zusatz für die Mails an den Kunden. */
    public static function mailNote(array $booking, string $kind): string
    {
        $p = self::forBooking((int) $booking['id']);
        if (!$p) {
            return '';
        }
        if ($kind === 'new' && $p['status'] === 'paid') {
            return 'Bezahlt: ' . Event::priceText((int) $p['amount_cents']) . ' per Online-Zahlung am ' . date('d.m.Y', (int) $p['paid_at']) . '.'
                . (self::invoicesActive() ? ' Ihre Rechnung erhalten Sie in einer eigenen E-Mail.' : '');
        }
        if ($kind !== 'new' && $p['status'] === 'refunded') {
            return 'Den Betrag von ' . Event::priceText((int) $p['refund_cents']) . ' erstatten wir auf Ihr ursprüngliches Zahlungsmittel. '
                . 'Das kann einige Tage dauern.' . (self::invoicesActive() && $p['invoice_step'] === 'done' ? ' Die Gutschrift zu Ihrer Rechnung erhalten Sie per E-Mail.' : '');
        }
        return '';
    }

    // ------------------------------------------------------------ Rechnung und Gutschrift (Aufträge)

    /** Arbeitet die anstehenden Schritte einer Zahlung ab. Mehrfacher Aufruf ist unschädlich (Sperre über job_next). */
    public static function runJob(int $paymentId, ?int $now = null): void
    {
        $now ??= time();
        if (!self::invoicesActive()) {
            return;
        }
        // Für 5 Minuten beanspruchen; parallel laufende Aufrufe (Webhook, Danke-Seite, Hintergrund) überspringen
        if (Db::execute('UPDATE payments SET job_next = ? WHERE id = ? AND job_next <= ?', [$now + 300, $paymentId, $now]) === 0) {
            return;
        }
        $p = Db::one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
        try {
            for ($i = 0; $i < 8 && ($step = self::nextStep($p)) !== null; $i++) {
                self::doStep($p, $step);
                $p = Db::one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
            }
            Db::update('payments', $paymentId, ['job_next' => 0, 'job_error' => '', 'job_attempts' => 0]);
        } catch (Throwable $e) {
            $attempts = (int) $p['job_attempts'] + 1;
            Db::update('payments', $paymentId, ['job_error' => $e->getMessage(), 'job_attempts' => $attempts,
                'job_next' => $attempts >= self::MAX_ATTEMPTS ? PHP_INT_MAX : $now + min(3600, 60 * 2 ** $attempts)]);
            log_error("Zahlung $paymentId: Rechnung/Gutschrift, Versuch $attempts: " . $e->getMessage());
            if ($attempts === 3 || $attempts === self::MAX_ATTEMPTS) {
                self::notifyOwner($p, 'Rechnung nicht erstellt', "Bei der Rechnung bzw. Gutschrift in sevDesk gab es einen Fehler (Versuch $attempts):\n\n"
                    . $e->getMessage() . ($attempts >= self::MAX_ATTEMPTS ? "\n\nPlanBar versucht es nicht mehr automatisch. Bitte in sevDesk von Hand erledigen oder in der Buchungsliste „Rechnung erneut versuchen“." : "\n\nPlanBar versucht es weiter."));
            }
        }
    }

    /** Nächster offener Schritt oder null. */
    public static function nextStep(array $p): ?string
    {
        if (!in_array($p['status'], ['paid', 'refunded'], true)) {
            return null;
        }
        if ($p['status'] === 'refunded' && in_array($p['invoice_step'], ['', 'contact'], true)) {
            return 'skip_invoice'; // erstattet, bevor eine Rechnung entstand
        }
        $invoice = ['' => 'contact', 'contact' => 'draft', 'draft' => 'send', 'sent' => 'book'][$p['invoice_step']] ?? null;
        if ($invoice !== null) {
            return $invoice;
        }
        if ($p['status'] === 'refunded' && $p['invoice_step'] === 'done') {
            return ['' => 'credit', 'draft' => 'credit_send', 'sent' => 'credit_book'][$p['credit_step']] ?? null;
        }
        return null;
    }

    private static function doStep(array $p, string $step): void
    {
        $sev = self::sevdesk() ?? throw new RuntimeException('sevDesk ist nicht eingerichtet.');
        $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $p['booking_id']]);
        $eventType = Booking::eventType((int) $booking['event_type_id']);
        $event = Event::load((int) $booking['event_type_id']);
        $id = (int) $p['id'];
        $company = setting('company', 'PlanBar');
        switch ($step) {
            case 'skip_invoice':
                Db::update('payments', $id, ['invoice_step' => 'skipped', 'credit_step' => 'skipped']);
                return;
            case 'contact':
                $lookup = mb_strtolower(trim($booking['email'])) . '|' . mb_strtolower($p['company']) . '|' . mb_strtolower($p['street']);
                $contact = (string) Db::value('SELECT contact_id FROM sevdesk_contacts WHERE lookup = ?', [$lookup]);
                if ($contact === '') {
                    $contact = $sev->createContact(['name' => $booking['name'], 'email' => $booking['email']] + $p);
                    Db::execute('INSERT OR REPLACE INTO sevdesk_contacts (lookup, contact_id, created) VALUES (?, ?, ?)', [$lookup, $contact, time()]);
                }
                Db::update('payments', $id, ['sevdesk_contact' => $contact, 'invoice_step' => 'contact']);
                return;
            case 'draft':
                $payload = Sevdesk::invoicePayload(['contact' => $p['sevdesk_contact'], 'contact_person' => self::option('sevdesk_user'),
                    'payment_method' => self::option('sevdesk_payment_method'), 'tax_rate' => (int) self::option('tax_rate'),
                    'invoice_date' => time(), 'paid_at' => (int) $p['paid_at'], 'title' => $eventType['title'], 'name' => $booking['name'],
                    'event_start' => (int) $event['start'], 'event_end' => (int) $event['end'], 'persons' => (int) $booking['persons'],
                    'unit_cents' => intdiv((int) $p['amount_cents'], max(1, (int) $booking['persons']))] + $p);
                try {
                    $invoice = $sev->createInvoice($payload);
                } catch (SevdeskError $e) {
                    if (stripos($e->getMessage(), 'contact') !== false || stripos($e->getMessage(), 'kontakt') !== false) {
                        // Kontakt in sevDesk gelöscht: beim nächsten Versuch neu anlegen
                        Db::execute('DELETE FROM sevdesk_contacts WHERE contact_id = ?', [$p['sevdesk_contact']]);
                        Db::update('payments', $id, ['invoice_step' => '', 'sevdesk_contact' => '']);
                    }
                    throw $e;
                }
                Db::update('payments', $id, ['sevdesk_invoice' => $invoice, 'invoice_step' => 'draft']);
                return;
            case 'send':
                $number = $sev->sendInvoice($p['sevdesk_invoice'], $booking['email'], 'Ihre Rechnung: ' . $eventType['title'],
                    "Guten Tag {$booking['name']},\n\nanbei erhalten Sie die Rechnung zu Ihrer Anmeldung für „{$eventType['title']}“ am "
                    . date_long((int) $event['start']) . ". Der Betrag ist bereits bezahlt.\n\nMit freundlichen Grüßen\n$company");
                Db::update('payments', $id, ['invoice_number' => $number, 'invoice_step' => 'sent']);
                return;
            case 'book':
                $sev->bookInvoice($p['sevdesk_invoice'], (int) $p['amount_cents'] / 100, (int) $p['paid_at'], self::option('sevdesk_check_account'));
                Db::update('payments', $id, ['invoice_step' => 'done']);
                return;
            case 'credit':
                if ((int) $p['refund_cents'] < (int) $p['amount_cents']) {
                    Db::update('payments', $id, ['credit_step' => 'manual']);
                    return;
                }
                [$note, $number] = $sev->cancelInvoice($p['sevdesk_invoice']);
                Db::update('payments', $id, ['sevdesk_credit_note' => $note, 'credit_note_number' => $number, 'credit_step' => 'draft']);
                return;
            case 'credit_send':
                $sev->sendCreditNote($p['sevdesk_credit_note'], $booking['email'], 'Ihre Gutschrift: ' . $eventType['title'],
                    "Guten Tag {$booking['name']},\n\nanbei erhalten Sie die Gutschrift zu Ihrer Rechnung {$p['invoice_number']}. "
                    . 'Den Betrag von ' . Event::priceText((int) $p['refund_cents']) . " haben wir auf Ihr ursprüngliches Zahlungsmittel erstattet.\n\nMit freundlichen Grüßen\n$company");
                Db::update('payments', $id, ['credit_step' => 'sent']);
                return;
            case 'credit_book':
                $sev->bookCreditNote($p['sevdesk_credit_note'], (int) $p['refund_cents'] / 100, (int) ($p['refunded_at'] ?: time()), self::option('sevdesk_check_account'));
                Db::update('payments', $id, ['credit_step' => 'done']);
                return;
        }
    }

    /** Hintergrundlauf (bin/worker.php): offene Zahlungen abgleichen, Aufträge abarbeiten. @return array<string,int> Zähler */
    public static function work(?int $now = null): array
    {
        $now ??= time();
        $count = ['abgeglichen' => 0, 'aufträge' => 0];
        $stripe = self::stripe();
        if ($stripe) {
            $due = Db::all("SELECT * FROM payments WHERE stripe_session <> '' AND ((status = 'open' AND expires < ?) OR status = 'processing') LIMIT 50", [$now - 60]);
            foreach ($due as $p) {
                try {
                    $session = $stripe->session($p['stripe_session']);
                    if (($session['status'] ?? '') === 'open' && (int) $p['expires'] < $now - 300) {
                        $session = $stripe->expire($p['stripe_session']);
                    }
                    self::applySession($session);
                    $count['abgeglichen']++;
                } catch (Throwable $e) {
                    log_error("Abgleich Zahlung {$p['id']}: " . $e->getMessage());
                }
            }
        }
        // Reservierungen ohne Stripe-Sitzung (Fehler beim Anlegen) nach Ablauf freigeben
        foreach (Db::all("SELECT * FROM payments WHERE stripe_session = '' AND status = 'open' AND expires < ?", [$now]) as $p) {
            self::release($p, 'failed');
        }
        if (self::invoicesActive()) {
            foreach (Db::all("SELECT id FROM payments WHERE status IN ('paid', 'refunded') AND job_next <= ?
                    AND (invoice_step NOT IN ('done', 'skipped') OR (status = 'refunded' AND invoice_step = 'done' AND credit_step NOT IN ('done', 'manual', 'skipped')))
                    ORDER BY id LIMIT 50", [$now]) as $z) {
                self::runJob((int) $z['id'], $now);
                $count['aufträge']++;
            }
        }
        return $count;
    }

    /** Nach Fehlern: Auftrag sofort neu anstoßen (Knopf im Terminplaner). */
    public static function retry(int $paymentId): void
    {
        Db::update('payments', $paymentId, ['job_next' => 0, 'job_attempts' => 0]);
        self::runJob($paymentId);
    }

    private static function notifyOwner(array $p, string $subject, string $text): void
    {
        try {
            $booking = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) $p['booking_id']]);
            $eventType = Booking::eventType((int) $booking['event_type_id']);
            $user = User::find((int) $eventType['user_id']);
            foreach (Booking::notificationRecipients($eventType, $user ? (string) $user['email'] : '') as $to) {
                Mailer::send($to, "$subject: {$eventType['title']} – {$booking['name']}", "$text\n\nAnmeldung: {$booking['name']} <{$booking['email']}>, "
                    . (int) $booking['persons'] . ' Person(en), ' . Event::priceText((int) $p['amount_cents']));
            }
        } catch (Throwable $e) {
            log_error('Benachrichtigung zur Zahlung fehlgeschlagen: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------ Anzeige

    /** Kurzer Stand für Terminplaner und Gästeliste, z. B. „bezahlt 50 € · RE-261230-121“. */
    public static function label(array $p): array
    {
        $amount = Event::priceText((int) $p['amount_cents']);
        [$text, $class] = match ($p['status']) {
            'open' => ['Zahlung offen bis ' . date('H:i', (int) $p['expires']) . ' Uhr', 'marke-grau'],
            'processing' => ['Zahlung wird bestätigt', 'marke-grau'],
            'paid' => ["bezahlt $amount", 'marke-gruen'],
            'refunded' => ['erstattet ' . Event::priceText((int) $p['refund_cents']), 'marke-grau'],
            'expired' => ['Zahlung abgebrochen', 'marke-grau'],
            default => ['Zahlung fehlgeschlagen', 'marke-rot'],
        };
        $details = [];
        if ($p['invoice_number'] !== '') {
            $details[] = 'Rechnung ' . $p['invoice_number'];
        }
        if ($p['credit_note_number'] !== '') {
            $details[] = 'Gutschrift ' . $p['credit_note_number'];
        }
        if ($p['credit_step'] === 'manual') {
            $details[] = 'Gutschrift von Hand anlegen';
        }
        if ($p['job_error'] !== '') {
            $details[] = 'Fehler: ' . $p['job_error'];
            $class = 'marke-rot';
        }
        if ((int) $p['test_mode'] === 1) {
            $details[] = 'Testmodus';
        }
        return [$text, $class, implode(' · ', $details)];
    }
}

/**
 * Führt Arbeit nach dem Senden der Antwort aus (Rechnung nach Zahlung, Gutschrift nach Absage), damit Kunde und Stripe
 * nicht warten. In der Kommandozeile (Tests, Worker) sofort.
 */
function after_response(callable $job): void
{
    static $jobs = null;
    if (PHP_SAPI === 'cli') {
        try {
            $job();
        } catch (Throwable $e) {
            log_error('Nacharbeit: ' . $e->getMessage());
        }
        return;
    }
    if ($jobs === null) {
        $jobs = [];
        ob_start();
        register_shutdown_function(function () use (&$jobs) {
            ignore_user_abort(true);
            if (!headers_sent()) {
                header('Connection: close');
                header('Content-Length: ' . (int) ob_get_length());
            }
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            foreach ($jobs as $j) {
                try {
                    $j();
                } catch (Throwable $e) {
                    log_error('Nacharbeit: ' . $e->getMessage());
                }
            }
        });
    }
    $jobs[] = $job;
}
