<?php
declare(strict_types=1);

/*
 * Öffentliche Seite einer Veranstaltung: /<slug> (eingebunden aus public/index.php).
 * Ablauf: Infos + Anmeldeformular → Prüfen → Bestätigung. Zustand in versteckten Feldern, ohne Cookies.
 */

const EVENT_STEPS = ['data' => 'Anmeldung', 'review' => 'Prüfen', 'done' => 'Bestätigung'];

function event_page(array $eventType): void
{
    $event = Event::load((int) $eventType['id']);
    if (!$event) {
        http_response_code(404);
        page('Nicht verfügbar', '<h1>Veranstaltung nicht verfügbar</h1>');
        return;
    }

    if (isset($_GET['done'])) {
        event_done($eventType, $event, (string) $_GET['done']);
        return;
    }

    $fields = Fields::forEventType((int) $eventType['id']);
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $values = Fields::values($fields, $post ? (array) ($_POST['f'] ?? []) : []);
    $name = $post ? (string) Fields::value(['type' => 'text'], $_POST['name'] ?? '') : '';
    $email = $post ? mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 200) : '';
    $privacy = $post && ($_POST['privacy'] ?? '') === 'yes';
    $persons = $post ? (int) ($_POST['persons'] ?? 1) : 1;
    $start = $post ? (int) ($_POST['t'] ?? 0) : time();
    $privacyUrl = setting('privacy_url');

    $free = Event::free($event, Event::taken((int) $eventType['id']));
    $open = Event::registrationOpen($event, time()) && $free > 0;
    $maxPersons = max(1, min((int) $event['max_persons'], $free));

    $target = $post ? (string) ($_POST['target'] ?? 'data') : 'data';
    if (!in_array($target, ['data', 'review', 'register'], true) || !$open) {
        $target = 'data';
    }
    $errors = [];
    if ($target !== 'data') {
        $errors = Fields::errors($fields, $values);
        if ($name === '') {
            $errors['name'] = 'Bitte geben Sie Ihren Namen an.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse an.';
        }
        if ($persons < 1 || $persons > $maxPersons) {
            $errors['persons'] = 'Bitte wählen Sie zwischen 1 und ' . $maxPersons . ' Personen.';
        }
        if ($privacyUrl !== '' && !$privacy) {
            $errors['privacy'] = 'Bitte stimmen Sie der Datenverarbeitung zu.';
        }
        if ($errors) {
            $target = 'data';
        }
    }

    if ($target === 'register') {
        if (trim((string) ($_POST['website'] ?? '')) !== '' || time() - $start < 3) {
            $target = 'review';
            $errors['general'] = 'Die Anmeldung konnte nicht abgeschlossen werden. Bitte versuchen Sie es noch einmal.';
        } elseif (!throttle('booking', 10, 3600)) {
            $target = 'review';
            $errors['general'] = 'Zu viele Anmeldungen von Ihrem Anschluss. Bitte versuchen Sie es später noch einmal.';
        } else {
            try {
                $b = Event::register($eventType, $name, $email, $persons, Fields::answers($fields, $values));
                redirect(event_type_url($eventType) . '?done=' . rawurlencode($b['token']));
            } catch (RegistrationNotPossible $e) {
                $target = 'data';
                $errors['general'] = $e->getMessage();
                $free = Event::free($event, Event::taken((int) $eventType['id']));
                $maxPersons = max(1, min((int) $event['max_persons'], $free));
            } catch (Throwable $e) {
                log_error('Anmeldung fehlgeschlagen: ' . $e->getMessage());
                $target = 'review';
                $errors['general'] = 'Die Anmeldung ist im Moment leider nicht möglich. Bitte versuchen Sie es später noch einmal.';
            }
        }
    }

    $html = event_head($eventType, $event, $free);
    if ($errors) {
        $html .= '<div class="meldung fehler" role="alert">' . e($errors['general'] ?? 'Bitte prüfen Sie die markierten Angaben.') . '</div>';
    }
    $form = '<form method="post" action="' . e(event_type_url($eventType)) . '" class="buchung" id="anmeldung"><input type="hidden" name="t" value="' . $start . '">';

    if ($target === 'review') {
        $price = (int) $event['price_cents'];
        $html .= '<h2>Bitte prüfen Sie Ihre Angaben</h2>' . $form
            . Fields::hidden($fields, $values)
            . '<input type="hidden" name="name" value="' . e($name) . '"><input type="hidden" name="email" value="' . e($email) . '">'
            . '<input type="hidden" name="persons" value="' . $persons . '">'
            . ($privacy ? '<input type="hidden" name="privacy" value="yes">' : '')
            . '<dl class="uebersicht"><dt>Veranstaltung</dt><dd>' . e($eventType['title']) . '<br>' . e(slot_text((int) $event['start'], (int) $event['end'])) . '</dd>'
            . '<dt>Personen</dt><dd>' . $persons . '</dd>'
            . ($price > 0 ? '<dt>Preis</dt><dd>' . e(Event::priceText($price * $persons)) . ($persons > 1 ? ' (' . e(Event::priceText($price)) . ' pro Person)' : '') . '</dd>' : '')
            . '<dt>Name</dt><dd>' . e($name) . '</dd><dt>E-Mail</dt><dd>' . e($email) . '</dd>';
        foreach (Fields::answers($fields, $values) as [$label, $value]) {
            $html .= '<dt>' . e($label) . '</dt><dd>' . nl2br(e($value !== '' ? $value : '–')) . '</dd>';
        }
        $html .= '</dl><div class="aktionen"><button type="submit" name="target" value="data" class="knopf" formnovalidate>Zurück</button>'
            . '<button type="submit" name="target" value="register" class="knopf primaer">' . ($price > 0 ? 'Verbindlich anmelden' : 'Jetzt anmelden') . '</button></div></form>';
        page($eventType['title'], $html, ['steps' => EVENT_STEPS, 'active' => 'review']);
        return;
    }

    $html .= event_info($eventType, $event);
    if ($open) {
        $options = '';
        for ($i = 1; $i <= $maxPersons; $i++) {
            $options .= '<option value="' . $i . '"' . ($i === $persons ? ' selected' : '') . '>' . $i . ($i === 1 ? ' Person' : ' Personen') . '</option>';
        }
        $html .= '<h2>Anmeldung</h2>' . $form
            . '<button type="submit" name="target" value="review" class="standard-knopf" tabindex="-1" aria-hidden="true">Weiter</button>'
            . '<div class="feld' . (isset($errors['persons']) ? ' hat-fehler' : '') . '"><label for="feld-persons">Anzahl Personen <span class="pflicht" aria-hidden="true">*</span></label>'
            . '<select id="feld-persons" name="persons">' . $options . '</select>'
            . (isset($errors['persons']) ? '<p class="feld-fehler">' . e($errors['persons']) . '</p>' : '') . '</div>'
            . Fields::html(['id' => 0, 'name' => 'name', 'type' => 'text', 'label' => 'Vor- und Nachname', 'required' => 1, 'note' => '', 'options' => '', 'autocomplete' => 'name'], $name, $errors['name'] ?? null)
            . Fields::html(['id' => 0, 'name' => 'email', 'type' => 'email', 'label' => 'E-Mail-Adresse', 'required' => 1, 'note' => 'An diese Adresse senden wir die Anmeldebestätigung.', 'options' => ''], $email, $errors['email'] ?? null);
        foreach ($fields as $f) {
            $html .= Fields::html($f, $values[(int) $f['id']] ?? '', $errors[(int) $f['id']] ?? null);
        }
        $html .= '<div class="hp" aria-hidden="true"><label>Webseite <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
        if ($privacyUrl !== '') {
            $html .= '<div class="feld' . (isset($errors['privacy']) ? ' hat-fehler' : '') . '"><label class="wahl-option einzel"><input type="checkbox" name="privacy" value="yes" required'
                . ($privacy ? ' checked' : '') . '> <span>Ich habe die <a href="' . e($privacyUrl) . '" target="_blank" rel="noopener">Datenschutzhinweise</a> gelesen und bin mit der Verarbeitung meiner Angaben zur Durchführung der Veranstaltung einverstanden. <span class="pflicht">*</span></span></label>'
                . (isset($errors['privacy']) ? '<p class="feld-fehler">' . e($errors['privacy']) . '</p>' : '') . '</div>';
        }
        $html .= '<p class="klein"><span class="pflicht">*</span> Pflichtangabe</p>'
            . '<div class="aktionen"><button type="submit" name="target" value="review" class="knopf primaer">Weiter</button></div></form>';
    }
    page($eventType['title'], $html, $open ? ['steps' => EVENT_STEPS, 'active' => 'data'] : []);
}

/** Bild, Titel, Eckdaten und Status (abgesagt, ausgebucht, Anmeldung geschlossen). */
function event_head(array $eventType, array $event, int $free): string
{
    $html = '';
    if (($image = Event::imageUrl($event)) !== '') {
        $html .= '<img class="va-bild" src="' . e($image) . '" alt="">';
    }
    $over = array_filter([$event['category'], date_long((int) $event['start'])]);
    $html .= '<p class="ueberzeile">' . e(implode(' · ', $over)) . '</p><h1>' . e($eventType['title']) . '</h1>';
    if (trim((string) $event['subtitle']) !== '') {
        $html .= '<p class="va-untertitel">' . e($event['subtitle']) . '</p>';
    }
    $time = timeOfDay((int) $event['start']) . '–' . timeOfDay((int) $event['end']) . ' Uhr'
        . ($event['doors_open'] !== null ? ' (Einlass ' . timeOfDay((int) $event['doors_open']) . ' Uhr)' : '');
    $price = (int) $event['price_cents'];
    $html .= '<dl class="uebersicht va-fakten"><dt>Datum</dt><dd>' . e(date_long((int) $event['start'])) . '</dd>'
        . '<dt>Uhrzeit</dt><dd>' . e($time) . '</dd>'
        . (Event::venueText($event) !== '' ? '<dt>Ort</dt><dd>' . e(Event::venueText($event)) . '</dd>' : '')
        . '<dt>Preis</dt><dd>' . ($price > 0 ? e(Event::priceText($price)) . ' pro Person' : 'kostenfrei, Anmeldung erforderlich')
        . (trim((string) $event['price_note']) !== '' ? '<br><span class="klein">' . e($event['price_note']) . '</span>' : '') . '</dd>'
        . ($event['status'] === 'published' ? '<dt>Plätze</dt><dd>' . ($free > 0 ? ($free <= 5 ? 'nur noch ' : '') . $free . ' frei' : 'ausgebucht') . '</dd>' : '')
        . '</dl>';
    if ($event['status'] === 'cancelled') {
        $html .= '<div class="meldung fehler" role="status"><strong>Diese Veranstaltung ist abgesagt.</strong> Alle Angemeldeten wurden per E-Mail informiert.</div>';
    } elseif ($free <= 0) {
        $html .= '<div class="meldung warnung" role="status">Die Veranstaltung ist leider ausgebucht.</div>' . paragraph(setting('contact_note'));
    } elseif (!Event::registrationOpen($event, time())) {
        $html .= '<div class="meldung warnung" role="status">Die Anmeldung ist geschlossen.</div>' . paragraph(setting('contact_note'));
    }
    return $html;
}

/** Beschreibung, Zielgruppe, Ablauf, Referenten, Hinweis zum Ort. */
function event_info(array $eventType, array $event): string
{
    $html = '<div class="einleitung">' . paragraph((string) $eventType['intro']) . '</div>';
    if (trim((string) $event['audience']) !== '') {
        $html .= '<h2>Für wen?</h2>' . paragraph((string) $event['audience']);
    }
    if ($agenda = Event::agenda((string) $event['agenda'])) {
        $html .= '<h2>Ablauf</h2><dl class="uebersicht va-ablauf">';
        foreach ($agenda as $p) {
            $html .= '<dt>' . e($p['time'] !== '' ? $p['time'] . ' Uhr' : '') . '</dt><dd>' . e($p['title']) . '</dd>';
        }
        $html .= '</dl>';
    }
    if ($speakers = Event::speakers((string) $event['speakers'])) {
        $html .= '<h2>' . (count($speakers) > 1 ? 'Referenten' : 'Referent') . '</h2><ul class="va-referenten">';
        foreach ($speakers as $r) {
            $html .= '<li><strong>' . e($r['name']) . '</strong>' . ($r['role'] !== '' ? ', ' . e($r['role']) : '') . '</li>';
        }
        $html .= '</ul>';
    }
    if (trim((string) $event['venue_note']) !== '') {
        $html .= '<h2>Anfahrt</h2>' . paragraph((string) $event['venue_note']);
    }
    return $html;
}

function event_done(array $eventType, array $event, string $token): void
{
    $b = Db::one('SELECT * FROM bookings WHERE token = ? AND event_type_id = ?', [$token, (int) $eventType['id']]);
    if (!$b) {
        redirect(event_type_url($eventType));
    }
    $html = '<div class="erfolg-symbol" aria-hidden="true">✓</div>'
        . '<h1>Sie sind angemeldet</h1>'
        . '<p>Eine Bestätigung mit allen Angaben wurde an <strong>' . e($b['email']) . '</strong> gesendet.</p>'
        . '<dl class="uebersicht"><dt>Veranstaltung</dt><dd>' . e($eventType['title']) . '</dd>'
        . '<dt>Termin</dt><dd>' . e(slot_text((int) $b['start'], (int) $b['end'])) . '</dd>'
        . (Event::venueText($event) !== '' ? '<dt>Ort</dt><dd>' . e(Event::venueText($event)) . '</dd>' : '')
        . '<dt>Personen</dt><dd>' . (int) $b['persons'] . '</dd></dl>'
        . paragraph((string) $eventType['confirmation'])
        . '<div class="aktionen links"><a class="knopf" href="' . e(event_type_url($eventType) . '?ics=' . rawurlencode($b['token'])) . '">In meinen Kalender übernehmen</a></div>';
    if (Booking::cancelPossible($b, $eventType)) {
        $html .= '<p class="klein">Falls Sie doch nicht kommen können, sagen Sie bitte über den Link in der Bestätigungsmail ab. So wird Ihr Platz für andere frei.</p>';
    }
    page('Angemeldet', $html, ['steps' => EVENT_STEPS, 'active' => 'done']);
}
