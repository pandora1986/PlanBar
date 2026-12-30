<?php
declare(strict_types=1);

final class SevdeskError extends RuntimeException
{
}

/**
 * sevDesk-API für Rechnungen zu bezahlten Anmeldungen. Nur die Aufrufe in ALLOWED sind möglich.
 * Mit der API-Adresse „simulation“ antwortet eine Nachbildung (Tests, Staging): Sie speichert unter
 * <data_dir>/sevdesk-simulation.json und schickt die Rechnungs-Mail über den normalen Mailer.
 * Erprobt am echten Konto am 30.12.2026, siehe docs/konzept-eventbuchung-stripe-sevdesk.md.
 */
final class Sevdesk
{
    public const SIMULATION = 'simulation';
    private const ALLOWED = [
        'GET /SevClient', 'GET /SevUser', 'GET /PaymentMethod', 'GET /CheckAccount', 'GET /Category',
        'POST /Contact', 'POST /ContactAddress', 'POST /CommunicationWay',
        'POST /Invoice/Factory/saveInvoice', 'POST /Invoice/{id}/sendViaEmail', 'PUT /Invoice/{id}/bookAmount',
        'POST /Invoice/{id}/cancelInvoice', 'POST /CreditNote/{id}/sendViaEmail', 'PUT /CreditNote/{id}/bookAmount',
    ];
    /** StaticCountry Deutschland */
    private const COUNTRY_GERMANY = 1;
    private const CATEGORY_CUSTOMER = 3;

    public function __construct(private string $token, private string $apiUrl = 'https://my.sevdesk.de/api/v1')
    {
        $this->apiUrl = rtrim($apiUrl, '/');
    }

    public function isSimulation(): bool
    {
        return $this->apiUrl === self::SIMULATION;
    }

    /** @return array<string,mixed> Antwort (objects) */
    public function call(string $method, string $path, array $query = [], ?array $json = null): mixed
    {
        $route = $method . ' ' . preg_replace('~/\d+(?=/|$)~', '/{id}', parse_url($path, PHP_URL_PATH));
        if (!in_array($route, self::ALLOWED, true)) {
            throw new SevdeskError("sevDesk-Aufruf nicht freigegeben: $route");
        }
        if ($this->isSimulation()) {
            return SevdeskSimulation::handle($method, $path, $query, $json ?? []);
        }
        $url = $this->apiUrl . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Authorization' => $this->token, 'Accept' => 'application/json'];
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        [$status, $response] = Http::request($method, $url, $headers, $json !== null ? json_encode($json, JSON_UNESCAPED_UNICODE) : null, 60);
        // sevDesk liefert in Texten teils rohe Steuerzeichen, daher JSON_INVALID_UTF8_IGNORE und Bereinigung
        $data = json_decode(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $response) ?? '', true, 512, JSON_INVALID_UTF8_IGNORE);
        if ($status >= 400 || !is_array($data)) {
            $message = is_array($data) ? (string) ($data['error']['message'] ?? 'unbekannter Fehler') : 'unerwartete Antwort';
            throw new SevdeskError("sevDesk: $message (HTTP $status)", $status);
        }
        return $data['objects'] ?? null;
    }

    /** Name des Kontos, zur Kontrolle beim Hinterlegen des Tokens. */
    public function accountName(): string
    {
        $o = $this->call('GET', '/SevClient');
        return (string) ($o[0]['name'] ?? '');
    }

    /** @return array<string,string> id => Name */
    public function options(string $what): array
    {
        $path = ['payment_method' => '/PaymentMethod', 'check_account' => '/CheckAccount', 'user' => '/SevUser'][$what];
        $list = [];
        foreach ((array) $this->call('GET', $path) as $o) {
            if ($what === 'check_account' && ($o['type'] ?? '') !== 'offline') {
                continue; // Zahlungen ohne Banktransaktion buchen nur Offline-/Verrechnungskonten
            }
            $list[(string) $o['id']] = (string) ($o['name'] ?? $o['fullname'] ?? $o['username'] ?? $o['id']);
        }
        return $list;
    }

    /** ID der Adresskategorie „Rechnungsanschrift“ (je Konto nachgeschlagen). */
    public function invoiceAddressCategory(): int
    {
        foreach ((array) $this->call('GET', '/Category', ['objectType' => 'ContactAddress']) as $c) {
            if (mb_strtolower(trim((string) $c['name'])) === 'rechnungsanschrift') {
                return (int) $c['id'];
            }
        }
        throw new SevdeskError('sevDesk: Adresskategorie „Rechnungsanschrift“ nicht gefunden.');
    }

    /** Legt einen Kunden mit Rechnungsanschrift und E-Mail an. @return string Kontakt-ID */
    public function createContact(array $c): string
    {
        $company = trim((string) $c['company']);
        [$first, $last] = self::splitName((string) $c['name']);
        $contact = $company !== ''
            ? ['name' => $company, 'vatNumber' => trim((string) $c['vat_id']) ?: null]
            : ['surename' => $first, 'familyname' => $last];
        $contact['category'] = ['id' => self::CATEGORY_CUSTOMER, 'objectName' => 'Category'];
        $contact['description'] = 'Angelegt von PlanBar (Online-Anmeldung)';
        $id = (string) ($this->call('POST', '/Contact', [], array_filter($contact, fn ($v) => $v !== null))['id'] ?? '');
        if ($id === '') {
            throw new SevdeskError('sevDesk: Kontakt ohne ID angelegt.');
        }
        if (self::isGermany((string) $c['country']) && trim((string) $c['street']) !== '') {
            $this->call('POST', '/ContactAddress', [], [
                'contact' => ['id' => (int) $id, 'objectName' => 'Contact'],
                'category' => ['id' => $this->invoiceAddressCategory(), 'objectName' => 'Category'],
                'street' => $c['street'], 'zip' => $c['postal_code'], 'city' => $c['city'],
                'name' => $company !== '' ? (string) $c['name'] : null,
                'country' => ['id' => self::COUNTRY_GERMANY, 'objectName' => 'StaticCountry'],
            ]);
        }
        $this->call('POST', '/CommunicationWay', [], [
            'contact' => ['id' => (int) $id, 'objectName' => 'Contact'], 'type' => 'EMAIL', 'value' => $c['email'],
            'key' => ['id' => $company !== '' ? 2 : 1, 'objectName' => 'CommunicationWayKey'], 'main' => true,
        ]);
        return $id;
    }

    /**
     * Inhalt der Rechnung (ohne API-Aufruf, für Tests): Leistungsdatum = Rechnungsdatum, Veranstaltungstag im Positionstext,
     * Bruttopreise (showNet = 0). Zeilenumbrüche im Fußtext als <br>, sonst fallen sie im PDF weg.
     */
    public static function invoicePayload(array $p): array
    {
        $date = local($p['invoice_date'])->format('Y-m-d');
        $address = implode("\n", array_filter([
            trim((string) $p['company']), trim((string) $p['name']), trim((string) $p['street']),
            trim($p['postal_code'] . ' ' . $p['city']), self::isGermany((string) $p['country']) ? '' : trim((string) $p['country']),
        ], fn ($l) => $l !== ''));
        $foot = 'Bereits bezahlt per Online-Zahlung (Stripe) am ' . local($p['paid_at'])->format('d.m.Y') . '. Vielen Dank.'
            . (trim((string) $p['vat_id']) !== '' ? '<br>USt-IdNr. des Leistungsempfängers: ' . e(trim((string) $p['vat_id'])) : '');
        return [
            'invoice' => [
                'objectName' => 'Invoice', 'mapAll' => true,
                'contact' => ['id' => (int) $p['contact'], 'objectName' => 'Contact'],
                'contactPerson' => ['id' => (int) $p['contact_person'], 'objectName' => 'SevUser'],
                'invoiceDate' => $date, 'deliveryDate' => $date,
                'header' => 'Rechnung ' . $p['title'],
                'footText' => $foot,
                'address' => $address,
                'paymentMethod' => ['id' => (int) $p['payment_method'], 'objectName' => 'PaymentMethod'],
                'status' => 100, 'taxRate' => $p['tax_rate'], 'taxText' => 'Umsatzsteuer ' . $p['tax_rate'] . '%',
                'taxRule' => ['id' => 1, 'objectName' => 'TaxRule'],
                'showNet' => '0', 'invoiceType' => 'RE', 'currency' => 'EUR',
            ],
            'invoicePosSave' => [[
                'objectName' => 'InvoicePos', 'mapAll' => true, 'positionNumber' => 1,
                'name' => 'Teilnahme ' . $p['title'] . ' am ' . local($p['event_start'])->format('d.m.Y'),
                'text' => $p['persons'] . ($p['persons'] === 1 ? ' Person' : ' Personen') . ', ' . slot_text($p['event_start'], $p['event_end']),
                'quantity' => $p['persons'], 'price' => round($p['unit_cents'] / 100, 2), 'taxRate' => $p['tax_rate'],
                'unity' => ['id' => 1, 'objectName' => 'Unity'],
            ]],
        ];
    }

    /** @return string Rechnungs-ID (Entwurf) */
    public function createInvoice(array $payload): string
    {
        $o = $this->call('POST', '/Invoice/Factory/saveInvoice', [], $payload);
        $id = (string) ($o['invoice']['id'] ?? '');
        if ($id === '') {
            throw new SevdeskError('sevDesk: Rechnung ohne ID angelegt.');
        }
        return $id;
    }

    /** Versendet per Mail; erst dabei vergibt sevDesk die Nummer. @return string Rechnungsnummer */
    public function sendInvoice(string $id, string $to, string $subject, string $text): string
    {
        $o = $this->call('POST', "/Invoice/$id/sendViaEmail", [], ['toEmail' => $to, 'subject' => $subject, 'text' => $text, 'copy' => false]);
        return (string) ($o['object']['invoiceNumber'] ?? '');
    }

    public function bookInvoice(string $id, float $amount, int $date, string $checkAccount): void
    {
        $this->call('PUT', "/Invoice/$id/bookAmount", [], ['amount' => $amount, 'date' => $date, 'type' => 'FULL_PAYMENT',
            'checkAccount' => ['id' => (int) $checkAccount, 'objectName' => 'CheckAccount'], 'createFeed' => true]);
    }

    /** Storno einer bezahlten Rechnung: sevDesk legt eine Gutschrift als Entwurf an. @return array{0:string,1:string} [ID, Nummer] */
    public function cancelInvoice(string $id): array
    {
        $o = $this->call('POST', "/Invoice/$id/cancelInvoice");
        return [(string) ($o['id'] ?? ''), (string) ($o['creditNoteNumber'] ?? '')];
    }

    public function sendCreditNote(string $id, string $to, string $subject, string $text): void
    {
        $this->call('POST', "/CreditNote/$id/sendViaEmail", [], ['toEmail' => $to, 'subject' => $subject, 'text' => $text, 'copy' => false]);
    }

    /** Rückzahlung der Gutschrift: negativer Betrag, sonst bucht sevDesk einen zweiten Zahlungseingang. */
    public function bookCreditNote(string $id, float $amount, int $date, string $checkAccount): void
    {
        $this->call('PUT', "/CreditNote/$id/bookAmount", [], ['amount' => -abs($amount), 'date' => $date, 'type' => 'FULL_PAYMENT',
            'checkAccount' => ['id' => (int) $checkAccount, 'objectName' => 'CheckAccount'], 'createFeed' => true]);
    }

    /** „Anna Maria Muster“ → ['Anna Maria', 'Muster'] */
    public static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $last = count($parts) > 1 ? array_pop($parts) : '';
        return [implode(' ', $parts), $last];
    }

    public static function isGermany(string $country): bool
    {
        return in_array(mb_strtolower(trim($country)), ['', 'de', 'deutschland', 'germany'], true);
    }
}

/** Nachbildung der benötigten sevDesk-Aufrufe, Zustand in <data_dir>/sevdesk-simulation.json. */
final class SevdeskSimulation
{
    public static function file(): string
    {
        return config()['data_dir'] . '/sevdesk-simulation.json';
    }

    public static function state(): array
    {
        $s = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
        return is_array($s) ? $s : ['next' => 1, 'contacts' => [], 'invoices' => [], 'credit_notes' => [], 'bookings' => []];
    }

    private static function save(array $s): void
    {
        file_put_contents(self::file(), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public static function handle(string $method, string $path, array $query, array $json): mixed
    {
        $s = self::state();
        $id = (string) (1000 + $s['next']++);
        $result = match (true) {
            $path === '/SevClient' => [['name' => 'Simulation (kein echtes sevDesk)']],
            $path === '/SevUser' => [['id' => '1', 'fullname' => 'Simulation']],
            $path === '/PaymentMethod' => [['id' => '1', 'name' => 'Online-Zahlung (Simulation)']],
            $path === '/CheckAccount' => [['id' => '1', 'name' => 'Stripe (Simulation)', 'type' => 'offline']],
            $path === '/Category' => [['id' => '47', 'name' => 'Rechnungsanschrift']],
            $path === '/Contact' => (function () use (&$s, $id, $json) {
                $s['contacts'][$id] = $json;
                return ['id' => $id];
            })(),
            $path === '/ContactAddress', $path === '/CommunicationWay' => ['id' => $id],
            $path === '/Invoice/Factory/saveInvoice' => (function () use (&$s, $id, $json) {
                if (!isset($s['contacts'][(string) ($json['invoice']['contact']['id'] ?? '')])) {
                    throw new SevdeskError('sevDesk: Kontakt nicht gefunden (Simulation)', 400);
                }
                $s['invoices'][$id] = ['data' => $json, 'number' => '', 'status' => 100];
                return ['invoice' => ['id' => $id]];
            })(),
            (bool) preg_match('~^/Invoice/(\d+)/sendViaEmail$~', $path, $m) => (function () use (&$s, $m, $json) {
                $inv = &$s['invoices'][$m[1]];
                $inv['number'] = 'RE-SIM-' . $m[1];
                $inv['status'] = 200;
                Mailer::send((string) $json['toEmail'], (string) $json['subject'], $json['text'] . "\n\n(Simulation von sevDesk: Rechnung {$inv['number']}, kein PDF)");
                return ['object' => ['invoiceNumber' => $inv['number']]];
            })(),
            (bool) preg_match('~^/Invoice/(\d+)/bookAmount$~', $path, $m) => (function () use (&$s, $m, $json) {
                $s['invoices'][$m[1]]['status'] = 1000;
                $s['bookings'][] = ['invoice' => $m[1], 'amount' => $json['amount']];
                return ['toStatus' => '1000'];
            })(),
            (bool) preg_match('~^/Invoice/(\d+)/cancelInvoice$~', $path, $m) => (function () use (&$s, $m, $id) {
                $s['credit_notes'][$id] = ['invoice' => $m[1], 'number' => 'GU-SIM-' . $id, 'status' => 100];
                return ['id' => $id, 'objectName' => 'CreditNote', 'creditNoteNumber' => 'GU-SIM-' . $id];
            })(),
            (bool) preg_match('~^/CreditNote/(\d+)/sendViaEmail$~', $path, $m) => (function () use (&$s, $m, $json) {
                $s['credit_notes'][$m[1]]['status'] = 200;
                Mailer::send((string) $json['toEmail'], (string) $json['subject'], $json['text'] . "\n\n(Simulation von sevDesk: Gutschrift, kein PDF)");
                return ['id' => $m[1]];
            })(),
            (bool) preg_match('~^/CreditNote/(\d+)/bookAmount$~', $path, $m) => (function () use (&$s, $m, $json) {
                $s['credit_notes'][$m[1]]['status'] = $json['amount'] < 0 ? 1000 : 750;
                $s['bookings'][] = ['credit_note' => $m[1], 'amount' => $json['amount']];
                return ['toStatus' => (string) $s['credit_notes'][$m[1]]['status']];
            })(),
            default => throw new SevdeskError("Simulation kennt $method $path nicht"),
        };
        self::save($s);
        return $result;
    }
}
