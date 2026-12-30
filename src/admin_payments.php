<?php
declare(strict_types=1);

/*
 * Nutzerverwaltung → Einstellungen → Zahlung und Rechnung. Schlüssel werden verschlüsselt gespeichert und nie wieder angezeigt
 * (nur Art und letzte vier Zeichen). Ist ein Wert in der Server-Konfiguration gesetzt (PB_STRIPE_SECRET_KEY …), ist das Feld gesperrt.
 */

function admin_payments_save(): void
{
    if (!User::encryptionReady()) {
        message('fehler', 'Zum Speichern der Schlüssel fehlt PB_SECRET_KEY (config.php: secret_key).');
        return;
    }
    $input = (array) ($_POST['pay'] ?? []);
    foreach (Payments::SECRETS as $name => $label) {
        if (Payments::fromServer($name) !== '') {
            continue;
        }
        if (!empty($input['remove_' . $name])) {
            Payments::saveSecret($name, '');
            message('ok', "$label entfernt.");
            continue;
        }
        $value = trim((string) ($input[$name] ?? ''));
        if ($value === '') {
            continue; // unverändert
        }
        $check = admin_payments_check($name, $value);
        if ($check[0] === 'fehler') {
            message('fehler', "$label nicht gespeichert: {$check[1]}");
            continue;
        }
        Payments::saveSecret($name, $value);
        message($check[0], "$label gespeichert. {$check[1]}");
    }
    foreach (['sevdesk_payment_method', 'sevdesk_check_account', 'sevdesk_user'] as $k) {
        if (Payments::fromServer($k) === '' && isset($input[$k])) {
            set_setting('pay_' . $k, preg_match('/^\d{1,12}$/', (string) $input[$k]) ? (string) $input[$k] : '');
        }
    }
    if (isset($input['tax_rate']) && in_array((int) $input['tax_rate'], Payments::TAX_RATES, true)) {
        set_setting('pay_tax_rate', (string) (int) $input['tax_rate']);
    }
}

/** Prüft einen neuen Schlüssel mit einem lesenden Aufruf. @return array{0:string,1:string} [ok|warnung|fehler, Text] */
function admin_payments_check(string $name, string $value): array
{
    try {
        if ($name === 'stripe_key') {
            if (!Stripe::looksValid($value)) {
                return ['fehler', 'Erwartet wird ein geheimer Schlüssel, der mit rk_live_, rk_test_, sk_live_ oder sk_test_ beginnt (nicht der öffentliche pk_…).'];
            }
            (new Stripe($value, Payments::fromServer('stripe_api_url') ?: 'https://api.stripe.com/v1'))->balance();
            $mode = Stripe::isTestKey($value) ? 'Testmodus – es wird nichts abgebucht.' : 'Livemodus – Zahlungen sind echt.';
            return Stripe::isRestrictedKey($value)
                ? ['ok', "Verbindung geprüft, $mode"]
                : ['warnung', "Verbindung geprüft, $mode Empfehlung: statt des vollen Geheimschlüssels einen eingeschränkten Schlüssel (rk_…) verwenden."];
        }
        if ($name === 'stripe_webhook_secret') {
            return preg_match('/^whsec_[0-9A-Za-z]{16,}$/', $value) ? ['ok', ''] : ['fehler', 'Das Geheimnis beginnt mit whsec_.'];
        }
        if (!preg_match('/^[0-9a-f]{32}$/', $value)) {
            return ['fehler', 'Der API-Token von sevDesk besteht aus 32 Zeichen (0–9, a–f).'];
        }
        $account = (new Sevdesk($value))->accountName();
        return ['ok', "sevDesk-Konto: $account – bitte prüfen, ob es das richtige ist, und unten Zahlungsart und Verrechnungskonto wählen."];
    } catch (Throwable $e) {
        return ['fehler', 'Prüfung fehlgeschlagen: ' . $e->getMessage()];
    }
}

function admin_payments_html(): string
{
    $base = base_url();
    $html = '<form method="post" action="?s=settings" class="block" id="zahlung">' . csrf_field() . '<input type="hidden" name="payments" value="1">'
        . '<h2>Zahlung und Rechnung</h2>'
        . '<p class="hilfe">Mit hinterlegtem Stripe-Schlüssel gilt für jede Veranstaltung mit Preis: Anmeldung nur mit Online-Zahlung. '
        . 'Mit sevDesk-Token erhält der Kunde nach der Zahlung automatisch eine Rechnung aus sevDesk, bei einer Erstattung eine Gutschrift. '
        . 'Schlüssel werden verschlüsselt gespeichert und nach dem Speichern nicht mehr angezeigt.</p>';

    $status = Payments::active()
        ? (Payments::testMode() ? '<span class="marke-grau">Testmodus</span> Online-Zahlung aktiv, es wird nichts abgebucht.' : '<span class="marke-gruen">Live</span> Online-Zahlung aktiv.')
        : '<span class="marke-grau">aus</span> Kein Stripe-Schlüssel hinterlegt, Veranstaltungen mit Preis laufen ohne Online-Zahlung.';
    $html .= '<p>' . $status . (Payments::active() ? (Payments::invoicesActive() ? ' Rechnungen aus sevDesk: aktiv' . (Payments::invoiceSimulation() ? ' (Simulation)' : '') . '.' : ' Rechnungen aus sevDesk: nicht eingerichtet.') : '') . '</p>';

    $hints = [
        'stripe_key' => 'Stripe-Dashboard → Entwickler → API-Schlüssel → <em>Eingeschränkten Schlüssel erstellen</em> mit den Rechten Checkout Sessions: Schreiben, PaymentIntents: Lesen, Refunds: Schreiben, Charges: Lesen.',
        'stripe_webhook_secret' => 'Stripe-Dashboard → Entwickler → Webhooks → Endpunkt <code>' . e($base) . '/api/stripe-webhook.php</code> mit den Ereignissen '
            . '<code>checkout.session.completed</code>, <code>checkout.session.expired</code>, <code>checkout.session.async_payment_succeeded</code>, '
            . '<code>checkout.session.async_payment_failed</code>, <code>charge.refunded</code>. Ohne Webhook bestätigt PlanBar Zahlungen über die Rückkehrseite und den Abgleich jede Minute.',
        'sevdesk_token' => 'sevDesk → Einstellungen → Benutzer → API-Token. Der Token hat vollen Zugriff auf das sevDesk-Konto.',
    ];
    foreach (Payments::SECRETS as $name => $label) {
        $html .= '<div class="feld"><label for="pay-' . $name . '">' . e($label) . '</label>';
        if (Payments::fromServer($name) !== '') {
            $html .= '<p><code>' . e(Payments::mask(Payments::fromServer($name))) . '</code> aus der Server-Konfiguration – hier nicht änderbar.</p>';
        } else {
            [$mask, $when] = array_pad(explode('|', setting('pay_' . $name . '_info')), 2, '');
            $html .= '<input type="password" id="pay-' . $name . '" name="pay[' . $name . ']" autocomplete="off" spellcheck="false" placeholder="'
                . ($mask !== '' ? e('gespeichert: ' . $mask . ' – zum Ändern neu eintragen') : 'nicht hinterlegt') . '">';
            if ($mask !== '') {
                $html .= '<p class="hilfe">Gespeichert am ' . e(date('d.m.Y H:i', (int) $when)) . '. <label class="schalter"><input type="checkbox" name="pay[remove_' . $name . ']" value="1"> entfernen</label></p>';
            }
        }
        $html .= '<p class="hilfe">' . $hints[$name] . '</p></div>';
    }

    if (Payments::invoiceSimulation() && !Payments::sevdeskSimulation()) {
        $html .= '<div class="meldung warnung">Stripe ist im Testmodus: Rechnungen und Gutschriften werden deshalb nur <strong>simuliert</strong> '
            . '(Mail an den Teilnehmer mit Hinweis „Simulation“), im sevDesk-Konto entsteht nichts. Mit dem Liveschlüssel gehen sie an sevDesk.</div>';
    }
    $sev = Payments::sevdeskAccount();
    if ($sev) {
        try {
            $html .= '<p class="hilfe">sevDesk-Konto: <strong>' . e($sev->accountName()) . '</strong></p><div class="raster3">';
            $select = function (string $k, string $label, array $options, string $help) {
                $current = Payments::sevdeskSimulation() ? '1' : setting('pay_' . $k);
                $locked = Payments::fromServer($k) !== '';
                $h = '<div class="feld"><label for="pay-' . $k . '">' . e($label) . '</label><select id="pay-' . $k . '" name="pay[' . $k . ']"' . ($locked ? ' disabled' : '') . '>'
                    . '<option value="">– bitte wählen –</option>';
                foreach ($options as $id => $name) {
                    $h .= '<option value="' . e($id) . '"' . ((string) $id === $current ? ' selected' : '') . '>' . e($name) . '</option>';
                }
                return $h . '</select><p class="hilfe">' . e($help) . '</p></div>';
            };
            $html .= $select('sevdesk_payment_method', 'Zahlungsart auf der Rechnung', $sev->options('payment_method'), 'z. B. „Online-Zahlung“')
                . $select('sevdesk_check_account', 'Verrechnungskonto', $sev->options('check_account'), 'Offline-Konto, auf dem Zahlung und Erstattung gebucht werden, z. B. „Stripe“')
                . $select('sevdesk_user', 'Ansprechpartner auf der Rechnung', $sev->options('user'), 'sevDesk-Benutzer')
                . '</div>';
        } catch (Throwable $e) {
            $html .= '<div class="meldung fehler">sevDesk nicht erreichbar: ' . e($e->getMessage()) . '</div>';
        }
    }
    $html .= '<div class="feld"><label for="pay-tax_rate">Umsatzsteuer auf Veranstaltungen</label><select id="pay-tax_rate" name="pay[tax_rate]">';
    foreach (Payments::TAX_RATES as $rate) {
        $html .= '<option value="' . $rate . '"' . ((int) Payments::option('tax_rate') === $rate ? ' selected' : '') . '>' . $rate . ' %</option>';
    }
    $html .= '</select><p class="hilfe">Die Preise der Veranstaltungen sind Bruttopreise; die Rechnung weist die Umsatzsteuer aus.</p></div>'
        . '<div class="leiste"><button class="knopf primaer" type="submit">Speichern und prüfen</button></div></form>';
    return $html;
}
