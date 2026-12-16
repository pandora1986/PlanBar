<?php
declare(strict_types=1);

/*
 * Öffentliche Terminbuchung: /<slug>  (oder index.php?a=<slug>)
 * Ablauf: [Fragen] → Termin → Ihre Daten → Prüfen → Bestätigung.
 * Der Zustand wird als versteckte Formularfelder weitergegeben (keine Cookies nötig,
 * funktioniert dadurch auch eingebettet in Nextcloud „Externe Seiten“ oder fremde Webseiten).
 */

require __DIR__ . '/../src/bootstrap.php';
security_header(false);

$slug = trim((string) ($_GET['a'] ?? ''), '/');

if ($slug === '') {
    $list = setting('overview') === '1' ? Db::all('SELECT * FROM event_types WHERE active = 1 ORDER BY title') : [];
    $html = '<h1>Online-Terminbuchung</h1>';
    if ($list) {
        $html .= '<ul class="aktionsliste">';
        foreach ($list as $a) {
            $html .= '<li><a href="' . e(event_type_url($a)) . '">' . e($a['title']) . '</a></li>';
        }
        $html .= '</ul>';
    } else {
        $html .= '<p>Bitte verwenden Sie den Buchungslink, den Sie von uns erhalten haben.</p>';
    }
    page('Terminbuchung', $html);
    exit;
}

$eventType = Db::one('SELECT * FROM event_types WHERE slug = ?', [$slug]);
if ($eventType) {
    Templates::forEventType($eventType);
}
if (!$eventType || (int) $eventType['active'] !== 1) {
    http_response_code(404);
    page('Nicht verfügbar', '<h1>Terminbuchung nicht verfügbar</h1><p>Diese Terminbuchung gibt es nicht oder sie ist derzeit geschlossen.</p>'
        . paragraph(setting('contact_note')));
    exit;
}

// Kalenderdatei zum Herunterladen
if (isset($_GET['ics'])) {
    $b = Db::one('SELECT * FROM bookings WHERE token = ? AND event_type_id = ?', [(string) $_GET['ics'], (int) $eventType['id']]);
    if (!$b) {
        http_response_code(404);
        exit('Nicht gefunden');
    }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="termin.ics"');
    echo Booking::icsForCustomer($b, $eventType, $b['status'] !== 'confirmed');
    exit;
}

// Veranstaltungen haben einen eigenen Ablauf (Infos, Personenzahl, kein Kalender)
if (($eventType['kind'] ?? 'appointment') === 'event') {
    require __DIR__ . '/../src/event_page.php';
    event_page($eventType);
    exit;
}

// Bestätigungsseite nach erfolgreicher Buchung
if (isset($_GET['done'])) {
    $b = Db::one('SELECT * FROM bookings WHERE token = ? AND event_type_id = ?', [(string) $_GET['done'], (int) $eventType['id']]);
    if (!$b) {
        redirect(event_type_url($eventType));
    }
    $html = '<div class="erfolg-symbol" aria-hidden="true">✓</div>'
        . '<h1>Ihr Termin ist gebucht</h1>'
        . '<p>Eine Bestätigung mit allen Angaben wurde an <strong>' . e($b['email']) . '</strong> gesendet.</p>'
        . '<dl class="uebersicht"><dt>Termin</dt><dd>' . e(slot_text((int) $b['start'], (int) $b['end'])) . '</dd>'
        . (trim((string) $eventType['location']) !== '' ? '<dt>Ort</dt><dd>' . nl2br(e($eventType['location'])) . '</dd>' : '')
        . '<dt>Anliegen</dt><dd>' . e($eventType['title']) . '</dd></dl>'
        . paragraph((string) $eventType['confirmation'])
        . '<div class="aktionen links"><a class="knopf" href="' . e(event_type_url($eventType) . '?ics=' . rawurlencode($b['token'])) . '">In meinen Kalender übernehmen</a></div>';
    if (Booking::cancelPossible($b, $eventType)) {
        $html .= '<p class="klein">Falls Sie den Termin nicht wahrnehmen können, können Sie ihn über den Link in der Bestätigungsmail absagen.</p>';
    }
    page('Termin gebucht', $html);
    exit;
}

$allFields = Fields::forEventType((int) $eventType['id']);
$questions = array_values(array_filter($allFields, fn ($f) => $f['step'] === 'questions'));
$dataFields = array_values(array_filter($allFields, fn ($f) => $f['step'] !== 'questions'));

$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$values = Fields::values($allFields, $post ? (array) ($_POST['f'] ?? []) : []);
$slot = $post ? (int) ($_POST['slot'] ?? 0) : 0;
$name = $post ? (string) Fields::value(['type' => 'text'], $_POST['name'] ?? '') : '';
$email = $post ? mb_substr(trim((string) ($_POST['email'] ?? '')), 0, 200) : '';
$privacy = $post && ($_POST['privacy'] ?? '') === 'yes';
$start = $post ? (int) ($_POST['t'] ?? 0) : time();
$privacyUrl = setting('privacy_url');

$steps = [];
if ($questions) {
    $steps['questions'] = 'Fragen';
}
$steps += ['appointment' => 'Termin', 'data' => 'Ihre Daten', 'review' => 'Prüfen'];

$target = $post ? (string) ($_POST['target'] ?? '') : '';
if (!isset($steps[$target]) && $target !== 'book') {
    $target = array_key_first($steps);
}
// Tag oder Monat im Kalender gewählt (ohne JavaScript): Terminschritt erneut anzeigen
if ($post && isset($steps['appointment']) && !isset($_POST['slot']) && (isset($_POST['day']) || isset($_POST['month']))) {
    $target = 'appointment';
}

$check = function (string $step) use ($questions, $dataFields, $values, $slot, $name, $email, $privacy, $privacyUrl): array {
    switch ($step) {
        case 'questions':
            return Fields::errors($questions, $values);
        case 'appointment':
            return $slot > time() ? [] : ['slot' => 'Bitte wählen Sie einen Termin.'];
        case 'data':
            $f = Fields::errors($dataFields, $values);
            if ($name === '') {
                $f['name'] = 'Bitte geben Sie Ihren Namen an.';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $f['email'] = 'Bitte geben Sie eine gültige E-Mail-Adresse an.';
            }
            if ($privacyUrl !== '' && !$privacy) {
                $f['privacy'] = 'Bitte stimmen Sie der Datenverarbeitung zu.';
            }
            return $f;
        default:
            return [];
    }
};

// Alle Schritte vor dem Ziel müssen gültig sein, sonst dorthin zurück
$errors = [];
$note = '';
foreach ([...array_keys($steps), 'book'] as $st) {
    if ($st === $target) {
        break;
    }
    $f = $check($st);
    if ($f) {
        $target = $st;
        $errors = $f;
        if ($st === 'appointment' && $slot === 0 && isset($_POST['slot'])) {
            $note = 'Der gewählte Termin liegt in der Vergangenheit.';
        }
        break;
    }
}

if ($target === 'book') {
    if (trim((string) ($_POST['website'] ?? '')) !== '' || time() - $start < 3) {
        $target = 'review';
        $errors['general'] = 'Die Buchung konnte nicht abgeschlossen werden. Bitte versuchen Sie es noch einmal.';
    } elseif (!throttle('booking', 10, 3600)) {
        $target = 'review';
        $errors['general'] = 'Zu viele Buchungen von Ihrem Anschluss. Bitte versuchen Sie es später noch einmal.';
    } else {
        try {
            $booking = Booking::book($eventType, $slot, $name, $email, [
                ...Fields::answers($questions, $values),
                ...Fields::answers($dataFields, $values),
            ]);
            redirect(event_type_url($eventType) . '?done=' . rawurlencode($booking['token']));
        } catch (SlotTaken $e) {
            $target = 'appointment';
            $note = 'Der gewählte Termin wurde gerade vergeben. Bitte wählen Sie einen anderen.';
            $slot = 0;
        } catch (Throwable $e) {
            log_error('Buchung fehlgeschlagen: ' . $e->getMessage());
            $target = 'review';
            $errors['general'] = 'Die Buchung ist im Moment leider nicht möglich (Terminkalender nicht erreichbar). Bitte versuchen Sie es später noch einmal.';
        }
    }
}

/** Versteckte Felder für alle Schritte außer dem angezeigten. */
$state = function (string $shown) use ($questions, $dataFields, $values, $slot, $name, $email, $privacy, $start): string {
    $h = '<input type="hidden" name="t" value="' . $start . '">';
    if ($shown !== 'questions') {
        $h .= Fields::hidden($questions, $values);
    }
    if ($shown !== 'appointment' && $slot > 0) {
        $h .= '<input type="hidden" name="slot" value="' . $slot . '">';
    }
    if ($shown !== 'data') {
        $h .= Fields::hidden($dataFields, $values);
        foreach (['name' => $name, 'email' => $email] as $k => $v) {
            if ($v !== '') {
                $h .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
            }
        }
        if ($privacy) {
            $h .= '<input type="hidden" name="privacy" value="yes">';
        }
    }
    return $h;
};

$first = array_key_first($steps) === $target;
$header = $first
    ? '<h1>' . e($eventType['title']) . '</h1><div class="einleitung">' . paragraph((string) $eventType['intro']) . '</div>'
    : '<p class="ueberzeile">' . e($eventType['title']) . '</p>';
$errorsBox = '';
if ($errors) {
    $errorsBox = '<div class="meldung fehler" role="alert">'
        . e($errors['general'] ?? 'Bitte prüfen Sie die markierten Angaben.') . '</div>';
}
if ($note !== '') {
    $errorsBox .= '<div class="meldung warnung" role="alert">' . e($note) . '</div>';
}
$formStart = '<form method="post" action="' . e(event_type_url($eventType)) . '" class="buchung">';
$back = function (string $after): string {
    return '<button type="submit" name="target" value="' . e($after) . '" class="knopf" formnovalidate>Zurück</button>';
};

$html = $header . $errorsBox;

switch ($target) {
    case 'questions':
        $html .= $formStart . $state('questions');
        foreach ($questions as $f) {
            $html .= Fields::html($f, $values[(int) $f['id']] ?? '', $errors[(int) $f['id']] ?? null);
        }
        $html .= '<div class="aktionen"><button type="submit" name="target" value="appointment" class="knopf primaer">Weiter</button></div></form>';
        break;

    case 'appointment':
        if (!$first) {
            $html .= '<h1>Termin wählen</h1>';
        }
        $info = ['Dauer: ' . (int) $eventType['duration'] . ' Minuten'];
        if (trim((string) $eventType['location']) !== '') {
            $info[] = 'Ort: ' . e($eventType['location']);
        }
        $html .= '<p class="info">' . implode(' · ', $info) . '</p>';
        try {
            $free = Booking::freeSlots($eventType);
            $calendarErrors = false;
        } catch (Throwable $e) {
            log_error('Freie Termine ' . $eventType['slug'] . ': ' . $e->getMessage());
            $free = [];
            $calendarErrors = true;
        }
        $html .= $formStart . $state('appointment') . '<input type="hidden" name="target" value="data">';
        if ($calendarErrors) {
            $html .= '<div class="meldung fehler">Die freien Termine können im Moment nicht geladen werden. Bitte versuchen Sie es in einigen Minuten noch einmal.</div>'
                . paragraph(setting('contact_note'));
        } elseif (!$free) {
            $html .= '<div class="meldung">Zurzeit sind keine Termine frei.</div>' . paragraph(setting('contact_note'));
        } else {
            $html .= slot_picker_html($free, $slot, (string) ($_POST['day'] ?? ''), (string) ($_POST['month'] ?? ''), (int) $eventType['seats'] > 1);
        }
        if ($questions) {
            $html .= '<div class="aktionen">' . $back('questions') . '</div>';
        }
        $html .= '</form>';
        break;

    case 'data':
        $html .= '<h1>Ihre Daten</h1>' . $formStart . $state('data')
            // Enter-Taste soll „Weiter“ auslösen (erster Submit-Knopf im Formular)
            . '<button type="submit" name="target" value="review" class="standard-knopf" tabindex="-1" aria-hidden="true">Weiter</button>'
            . '<p class="gewaehlt">Ihr Termin: <strong>' . e(slot_text($slot, $slot + (int) $eventType['duration'] * 60)) . '</strong>'
            . ' <button type="submit" name="target" value="appointment" class="link" formnovalidate>ändern</button></p>';
        $html .= Fields::html(['id' => 0, 'name' => 'name', 'type' => 'text', 'label' => 'Vor- und Nachname', 'required' => 1, 'note' => '', 'options' => '', 'autocomplete' => 'name'], $name, $errors['name'] ?? null);
        $html .= Fields::html(['id' => 0, 'name' => 'email', 'type' => 'email', 'label' => 'E-Mail-Adresse', 'required' => 1, 'note' => 'An diese Adresse senden wir die Terminbestätigung.', 'options' => ''], $email, $errors['email'] ?? null);
        foreach ($dataFields as $f) {
            $html .= Fields::html($f, $values[(int) $f['id']] ?? '', $errors[(int) $f['id']] ?? null);
        }
        // Spam-Falle: für Menschen unsichtbar
        $html .= '<div class="hp" aria-hidden="true"><label>Webseite <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
        if ($privacyUrl !== '') {
            $html .= '<div class="feld' . (isset($errors['privacy']) ? ' hat-fehler' : '') . '"><label class="wahl-option einzel"><input type="checkbox" name="privacy" value="yes" required'
                . ($privacy ? ' checked' : '') . '> <span>Ich habe die <a href="' . e($privacyUrl) . '" target="_blank" rel="noopener">Datenschutzhinweise</a> gelesen und bin mit der Verarbeitung meiner Angaben zur Terminvereinbarung einverstanden. <span class="pflicht">*</span></span></label>'
                . (isset($errors['privacy']) ? '<p class="feld-fehler">' . e($errors['privacy']) . '</p>' : '') . '</div>';
        }
        $html .= '<p class="klein"><span class="pflicht">*</span> Pflichtangabe</p>'
            . '<div class="aktionen">' . $back('appointment') . '<button type="submit" name="target" value="review" class="knopf primaer">Weiter</button></div></form>';
        break;

    case 'review':
        $update = fn (string $after) => ' <button type="submit" name="target" value="' . $after . '" class="link" formnovalidate>ändern</button>';
        $html .= '<h1>Bitte prüfen Sie Ihre Angaben</h1>' . $formStart . $state('review')
            . '<dl class="uebersicht">'
            . '<dt>Termin' . $update('appointment') . '</dt><dd>' . e(slot_text($slot, $slot + (int) $eventType['duration'] * 60)) . '</dd>';
        if (trim((string) $eventType['location']) !== '') {
            $html .= '<dt>Ort</dt><dd>' . nl2br(e($eventType['location'])) . '</dd>';
        }
        if ($questions) {
            foreach (Fields::answers($questions, $values) as $i => [$label, $value]) {
                $html .= '<dt>' . e($label) . ($i === 0 ? $update('questions') : '') . '</dt><dd>' . nl2br(e($value !== '' ? $value : '–')) . '</dd>';
            }
        }
        $html .= '<dt>Name' . $update('data') . '</dt><dd>' . e($name) . '</dd><dt>E-Mail</dt><dd>' . e($email) . '</dd>';
        foreach (Fields::answers($dataFields, $values) as [$label, $value]) {
            $html .= '<dt>' . e($label) . '</dt><dd>' . nl2br(e($value !== '' ? $value : '–')) . '</dd>';
        }
        $html .= '</dl><div class="aktionen">' . $back('data')
            . '<button type="submit" name="target" value="book" class="knopf primaer">Termin verbindlich buchen</button></div></form>';
        break;
}

page($eventType['title'], $html, ['steps' => [...$steps, 'done' => 'Bestätigung'], 'active' => $target, 'script' => $target === 'appointment' ? 'booking.js' : '']);
