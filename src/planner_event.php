<?php
declare(strict_types=1);

/*
 * Terminplaner: Veranstaltungen anlegen, bearbeiten, duplizieren, absagen und löschen (?s=event).
 * Eingebunden aus public/planer/index.php; nutzt dessen Hilfen (ME, own_event_type, read_fields, template_select …).
 */

const EVENT_DEFAULTS = [
    'id' => 0, 'title' => '', 'slug' => '', 'intro' => '', 'confirmation' => '', 'notification' => '', 'cancel_hours' => 0,
    'template_id' => null, 'status' => 'draft', 'category' => 'Seminar', 'subtitle' => '', 'summary' => '', 'audience' => '',
    'date' => '', 'start_time' => '19:00', 'end_time' => '21:00', 'doors_time' => '', 'deadline_date' => '',
    'venue' => '', 'street' => '', 'postal_code' => '', 'city' => '', 'venue_note' => '', 'image' => '', 'agenda' => '', 'speakers' => '',
    'capacity' => 20, 'max_persons' => 2, 'price' => '0', 'price_note' => '',
];
const CANCEL_OPTIONS = [-1 => 'nicht möglich', Booking::CANCEL_DAY_BEFORE => 'bis zum Vortag (23:59 Uhr)', 0 => 'bis Beginn', 2 => 'bis 2 Std. vorher', 12 => 'bis 12 Std. vorher', 24 => 'bis 24 Std. vorher',
    48 => 'bis 48 Std. vorher', 72 => 'bis 3 Tage vorher', 168 => 'bis 1 Woche vorher'];

/** Aktion + Veranstaltung als Formularwerte. */
function event_form_values(array $eventType, array $event): array
{
    $day = local((int) $event['start']);
    return [
        'id' => (int) $eventType['id'], 'title' => $eventType['title'], 'slug' => $eventType['slug'], 'intro' => $eventType['intro'],
        'confirmation' => $eventType['confirmation'], 'notification' => $eventType['notification'], 'cancel_hours' => (int) $eventType['cancel_hours'],
        'template_id' => $eventType['template_id'],
        'date' => $day->format('Y-m-d'), 'start_time' => $day->format('H:i'), 'end_time' => timeOfDay((int) $event['end']),
        'doors_time' => $event['doors_open'] !== null ? timeOfDay((int) $event['doors_open']) : '',
        'deadline_date' => $event['registration_deadline'] !== null ? local((int) $event['registration_deadline'])->format('Y-m-d') : '',
        'price' => Event::priceInput((int) $event['price_cents']),
    ] + $event;
}

/** Neue Veranstaltung: Ort aus der letzten eigenen Veranstaltung übernehmen. */
function event_new(): array
{
    $values = EVENT_DEFAULTS;
    $last = Db::one('SELECT e.* FROM events e JOIN event_types a ON a.id = e.event_type_id WHERE a.user_id = ? ORDER BY e.start DESC LIMIT 1', [ME]);
    if ($last) {
        foreach (['venue', 'street', 'postal_code', 'city', 'venue_note', 'capacity', 'max_persons'] as $k) {
            $values[$k] = $last[$k];
        }
    }
    return $values;
}

/** Zeitpunkt aus Datum (Y-m-d) und Uhrzeit (H:i) in der eingestellten Zeitzone, sonst null. */
function point_in_time(string $date, string $time): ?int
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, tz());
    return $d && $d->format('Y-m-d H:i') === $date . ' ' . $time ? $d->getTimestamp() : null;
}

/**
 * POST ?s=event. Leitet bei Erfolg weiter; bei Eingabefehlern Rückgabe [Werte, Felder, Fehler] für das Formular.
 * @return array{0:array,1:array,2:list<string>}
 */
function planner_event_save(): array
{
    $id = (int) ($_POST['id'] ?? 0);
    $eventType = $id > 0 ? own_event_type($id) : null;
    if ($id > 0 && (!$eventType || $eventType['kind'] !== 'event')) {
        not_found();
    }
    $old = $eventType ? Event::load($id) : null;

    if ($eventType && isset($_POST['duplicate'])) {
        $newId = duplicate_event_type($id);
        message('ok', 'Kopie als Entwurf angelegt. Bitte Titel und Datum anpassen.');
        redirect('?s=event&id=' . $newId);
    }
    if ($eventType && isset($_POST['delete'])) {
        $count = (int) Db::value('SELECT COUNT(*) FROM bookings WHERE event_type_id = ?', [$id]);
        if ($count > 0) {
            message('error', "Die Veranstaltung hat $count Anmeldung(en) und kann nicht gelöscht werden. Sagen Sie sie stattdessen ab.");
            redirect('?s=event&id=' . $id);
        }
        Db::execute('DELETE FROM event_types WHERE id = ?', [$id]);
        Event::deleteImage((string) ($old['image'] ?? ''));
        message('ok', 'Veranstaltung gelöscht.');
        redirect('?s=event_types');
    }
    if ($eventType && $old && isset($_POST['cancel_event'])) {
        if ($old['status'] === 'cancelled') {
            message('warning', 'Die Veranstaltung ist bereits abgesagt.');
        } else {
            $n = Event::cancelEvent($eventType);
            message('ok', 'Veranstaltung abgesagt. ' . ($n === 1 ? '1 Anmeldung wurde' : "$n Anmeldungen wurden") . ' storniert und per E-Mail informiert.');
        }
        redirect('?s=event&id=' . $id);
    }

    $input = (array) ($_POST['event'] ?? []);
    $values = EVENT_DEFAULTS;
    foreach ($values as $k => $default) {
        if (array_key_exists($k, $input) && !is_array($input[$k])) {
            $values[$k] = is_int($default) ? (int) $input[$k] : trim(str_replace("\r\n", "\n", (string) $input[$k]));
        }
    }
    $values['id'] = $id;
    $values['image'] = (string) ($old['image'] ?? '');
    $values['status'] = $old && $old['status'] === 'cancelled' ? 'cancelled' : (($input['status'] ?? '') === 'published' ? 'published' : 'draft');
    if (!in_array($values['category'], Event::CATEGORIES, true)) {
        $values['category'] = 'Sonstiges';
    }
    $templateId = (int) ($input['template_id'] ?? 0);
    $values['template_id'] = $templateId > 0 && Db::value('SELECT 1 FROM templates WHERE id = ?', [$templateId]) ? $templateId : null;

    $errors = [];
    if ($values['title'] === '') {
        $errors[] = 'Bitte einen Titel angeben.';
    }
    $start = point_in_time($values['date'], $values['start_time']);
    $end = point_in_time($values['date'], $values['end_time']);
    $doors = $values['doors_time'] !== '' ? point_in_time($values['date'], $values['doors_time']) : null;
    $deadline = $values['deadline_date'] !== '' ? point_in_time($values['deadline_date'], '23:59') : null;
    if ($start === null) {
        $errors[] = 'Bitte Datum und Beginn angeben.';
    } elseif ($end === null || $end <= $start) {
        $errors[] = 'Das Ende muss nach dem Beginn liegen (am selben Tag).';
    }
    if ($values['doors_time'] !== '' && ($doors === null || ($start !== null && $doors > $start))) {
        $errors[] = 'Der Einlass muss vor dem Beginn liegen.';
    }
    if ($values['deadline_date'] !== '' && $deadline === null) {
        $errors[] = 'Bitte ein gültiges Datum für den Anmeldeschluss angeben.';
    }
    if ($deadline !== null && $start !== null) {
        $deadline = min($deadline, $start);
    }
    if ($values['capacity'] < 1 || $values['capacity'] > 1000) {
        $errors[] = 'Plätze: zwischen 1 und 1000.';
    }
    if ($values['max_persons'] < 1 || $values['max_persons'] > 20) {
        $errors[] = 'Personen je Anmeldung: zwischen 1 und 20.';
    }
    $taken = $id > 0 ? Event::taken($id) : 0;
    if ($values['capacity'] < $taken) {
        $errors[] = "Es sind bereits $taken Plätze belegt. Weniger Plätze sind nicht möglich.";
    }
    $cents = Event::centsFrom($values['price']);
    if ($cents === null || $cents > 10000000) {
        $errors[] = 'Bitte einen gültigen Preis angeben, z. B. „25“ oder „24,50“ (0 = kostenfrei).';
    }
    if (!isset(CANCEL_OPTIONS[$values['cancel_hours']])) {
        $values['cancel_hours'] = 0;
    }
    foreach (preg_split('/[\s,;]+/', $values['notification'], -1, PREG_SPLIT_NO_EMPTY) as $m) {
        if (!filter_var($m, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Ungültige E-Mail-Adresse für Benachrichtigungen: ' . $m;
        }
    }
    $slugAuto = $values['slug'] === '';
    if ($slugAuto) {
        $values['slug'] = substr(slug_from($values['title']), 0, 70) . ($start ? '-' . local($start)->format('Y-m') : '');
        for ($i = 2, $base = $values['slug']; Db::value('SELECT 1 FROM event_types WHERE slug = ? AND id <> ?', [$values['slug'], $id]); $i++) {
            $values['slug'] = $base . '-' . $i;
        }
    }
    $values['slug'] = strtolower($values['slug']);
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $values['slug']) || in_array($values['slug'], ['admin', 'assets', 'cancel', 'api', 'planer', 'image'], true)) {
        $errors[] = 'Die Adresse darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.';
    } elseif (Db::value('SELECT 1 FROM event_types WHERE slug = ? AND id <> ?', [$values['slug'], $id])) {
        $errors[] = 'Die Adresse „' . $values['slug'] . '“ ist bereits vergeben.';
    }
    $fields = read_fields($errors);
    if ($errors) {
        if ($slugAuto) {
            $values['slug'] = '';
        }
        return [$values, $fields, $errors];
    }

    $eventData = [
        'status' => $values['status'], 'category' => $values['category'], 'subtitle' => mb_substr($values['subtitle'], 0, 200),
        'summary' => mb_substr($values['summary'], 0, 400), 'audience' => $values['audience'],
        'start' => $start, 'end' => $end, 'doors_open' => $doors, 'registration_deadline' => $deadline,
        'venue' => $values['venue'], 'street' => $values['street'], 'postal_code' => $values['postal_code'], 'city' => $values['city'], 'venue_note' => $values['venue_note'],
        'agenda' => $values['agenda'], 'speakers' => $values['speakers'], 'capacity' => $values['capacity'],
        'max_persons' => min($values['max_persons'], $values['capacity']), 'price_cents' => $cents, 'price_note' => mb_substr($values['price_note'], 0, 200),
        'updated' => time(),
    ];
    $minutes = max(5, intdiv($end - $start, 60));
    $typeData = [
        'title' => mb_substr($values['title'], 0, 200), 'slug' => $values['slug'], 'intro' => $values['intro'], 'location' => Event::venueText($eventData),
        'duration' => $minutes, 'interval' => $minutes, 'buffer' => 0, 'lead_time' => 0,
        'seats' => $values['capacity'], 'cancel_hours' => $values['cancel_hours'], 'calendar_mode' => 'none', 'calendar_url' => '', 'conflict_urls' => '',
        'notification' => $values['notification'], 'confirmation' => $values['confirmation'],
        'active' => $values['status'] === 'draft' ? 0 : 1, 'template_id' => $values['template_id'], 'kind' => 'event', 'user_id' => ME,
    ];
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    if ($id > 0) {
        Db::update('event_types', $id, $typeData);
        Db::execute('UPDATE events SET ' . implode(', ', array_map(fn ($k) => "$k = ?", array_keys($eventData))) . ' WHERE event_type_id = ?',
            [...array_values($eventData), $id]);
    } else {
        $id = Db::insert('event_types', $typeData + ['created' => time()]);
        Db::insert('events', ['event_type_id' => $id] + $eventData);
    }
    save_fields($id, $fields);
    $pdo->commit();

    $imageMessage = '';
    $upload = $_FILES['image'] ?? null;
    if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try {
            $new = Event::saveImage($upload, $id);
            Db::execute('UPDATE events SET image = ? WHERE event_type_id = ?', [$new, $id]);
            Event::deleteImage($values['image']);
        } catch (RuntimeException $e) {
            $imageMessage = $e->getMessage();
        }
    } elseif (!empty($_POST['remove_image']) && $values['image'] !== '') {
        Db::execute("UPDATE events SET image = '' WHERE event_type_id = ?", [$id]);
        Event::deleteImage($values['image']);
    }
    message('ok', 'Gespeichert' . ($values['status'] === 'published' ? ', die Veranstaltung ist öffentlich.' : ' (Entwurf, noch nicht öffentlich).'));
    if ($imageMessage !== '') {
        message('error', 'Bild: ' . $imageMessage);
    }
    redirect('?s=event&id=' . $id);
}

/** @param array{0:array,1:array,2:list<string>}|null $form Werte nach einem Eingabefehler */
function planner_event_page(?array $form = null): void
{
    $id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
    if ($form) {
        [$values, $fields, $errors] = $form;
    } elseif ($id > 0) {
        $eventType = own_event_type($id);
        $event = $eventType ? Event::load($id) : null;
        if (!$eventType || !$event) {
            not_found();
        }
        $values = event_form_values($eventType, $event);
        $fields = Fields::forEventType($id);
        $errors = [];
    } else {
        $values = event_new();
        $fields = [['id' => 0, 'label' => 'Telefonnummer', 'type' => 'tel', 'step' => 'data', 'options' => '', 'note' => 'Für kurzfristige Änderungen.', 'required' => 0, 'sort_order' => 10]];
        $errors = [];
    }
    $cancelled = $values['status'] === 'cancelled';
    $taken = $id > 0 ? Event::taken($id) : 0;
    $input = fn (string $k, string $type = 'text', string $extra = '') => '<input type="' . $type . '" id="ev-' . $k . '" name="event[' . $k . ']" value="' . e($values[$k]) . '"' . $extra . '>';
    $field = fn (string $k, string $label, string $control, string $help = '', string $class = '') => '<div class="field' . ($class !== '' ? ' ' . $class : '') . '"><label for="ev-' . $k . '">' . e($label) . '</label>' . $control
        . ($help !== '' ? '<p class="help">' . e($help) . '</p>' : '') . '</div>';
    $text = fn (string $k, int $rows, string $placeholder = '') => '<textarea id="ev-' . $k . '" name="event[' . $k . ']" rows="' . $rows . '" placeholder="' . e($placeholder) . '">' . e($values[$k]) . '</textarea>';

    $title = $id ? 'Veranstaltung bearbeiten' : 'Neue Veranstaltung';
    $html = '<p><a href="?s=event_types">← Alle Aktionen</a></p><div class="title-row"><h1>' . e($title) . '</h1>';
    if ($id && !$form) {
        $html .= '<div class="btn-group">' . ($values['status'] !== 'draft' ? '<a class="btn" href="' . e(event_type_url($values)) . '" target="_blank" rel="noopener">Anmeldeseite öffnen ↗</a>' : '')
            . '<a class="btn" href="?s=bookings&amp;event_type=' . $id . '&amp;filter=all">Teilnehmer (' . $taken . ')</a>'
            . '<a class="btn" href="?s=guest_list&amp;event_type=' . $id . '" target="_blank" rel="noopener">Gästeliste drucken ↗</a></div>';
    }
    $html .= '</div>';
    if ($errors) {
        $html .= '<div class="alert error" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $errors)) . '</ul></div>';
    }
    if ($cancelled) {
        $html .= '<div class="alert warning">Diese Veranstaltung ist abgesagt. Sie bleibt bis zu ihrem Termin mit dem Hinweis „abgesagt“ öffentlich sichtbar.</div>';
    }

    $html .= '<form method="post" action="?s=event" enctype="multipart/form-data" class="aktionsformular">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<button type="submit" name="save" value="1" class="default-btn" tabindex="-1" aria-hidden="true">Speichern</button>';

    $status = '<select id="ev-status" name="event[status]"' . ($cancelled ? ' disabled' : '') . '>';
    foreach (Event::STATUS as $k => $l) {
        if ($k !== 'cancelled' || $cancelled) {
            $status .= '<option value="' . $k . '"' . ($k === $values['status'] ? ' selected' : '') . '>' . e($l) . '</option>';
        }
    }
    $status .= '</select>';
    $category = '<select id="ev-category" name="event[category]">';
    foreach (Event::CATEGORIES as $k) {
        $category .= '<option' . ($k === $values['category'] ? ' selected' : '') . '>' . e($k) . '</option>';
    }
    $category .= '</select>';

    $html .= '<section class="block"><h2>Veranstaltung</h2><div class="grid2">'
        . $field('title', 'Titel', $input('title', 'text', ' required maxlength="200" placeholder="z. B. Infoabend Energiesparen"'))
        . $field('slug', 'Adresse der Anmeldeseite', '<div class="with-prefix"><span>' . e(base_url()) . '/</span>' . $input('slug', 'text', ' pattern="[a-z0-9][a-z0-9\-]*" maxlength="80" placeholder="wird aus Titel und Monat erzeugt"') . '</div>')
        . $field('subtitle', 'Untertitel (optional)', $input('subtitle', 'text', ' maxlength="200"'))
        . '<div class="grid2">' . $field('category', 'Art', $category) . $field('status', 'Sichtbarkeit', $status, 'Nur „Veröffentlicht“ erscheint öffentlich.') . '</div>'
        . '</div>'
        . $field('summary', 'Kurztext für die Übersicht', $text('summary', 2), '1–2 Sätze, erscheint in der Liste aller Veranstaltungen.')
        . $field('intro', 'Beschreibung', $text('intro', 7), 'Leerzeile = neuer Absatz, **fett**, Links werden automatisch erkannt.')
        . $field('audience', 'Für wen? (optional)', $text('audience', 2))
        . '</section>';

    $image = Event::imageUrl($values);
    $html .= '<section class="block"><h2>Bild</h2><div class="event-image-preview">'
        . ($image !== '' ? '<img src="' . e($image) . '" alt="Aktuelles Bild">' : '<p class="muted">Noch kein Bild.</p>')
        . '<div><div class="field"><label for="ev-image">' . ($image !== '' ? 'Neues Bild hochladen' : 'Bild hochladen') . '</label>'
        . '<input type="file" id="ev-image" name="image" accept="image/jpeg,image/png,image/webp">'
        . '<p class="help">JPEG, PNG oder WebP, höchstens ' . (Event::MAX_IMAGE / 1024 / 1024) . ' MB. Am besten ein Querformat-Foto mit etwa 1600 Pixel Breite.</p></div>'
        . ($image !== '' ? '<label class="toggle"><input type="checkbox" name="remove_image" value="1"> Bild entfernen</label>' : '')
        . '</div></div></section>';

    $html .= '<section class="block"><h2>Termin und Ort</h2><div class="grid4">'
        . $field('date', 'Datum', $input('date', 'date', ' required'))
        . $field('start_time', 'Beginn', $input('start_time', 'time', ' required step="300"'))
        . $field('end_time', 'Ende', $input('end_time', 'time', ' required step="300"'))
        . $field('doors_time', 'Einlass (optional)', $input('doors_time', 'time', ' step="300"'))
        . '</div><div class="grid4">'
        . $field('venue', 'Veranstaltungsort', $input('venue', 'text', ' placeholder="z. B. Gemeindesaal"'), '', 'span2')
        . $field('street', 'Straße und Hausnummer', $input('street'), '', 'span2')
        . $field('postal_code', 'PLZ', $input('postal_code', 'text', ' inputmode="numeric" maxlength="10"'))
        . $field('city', 'Ort', $input('city'), '', 'span3')
        . '</div>'
        . $field('venue_note', 'Hinweis zu Anfahrt, Parken, Barrierefreiheit (optional)', $text('venue_note', 2))
        . '<p class="help">Eine veröffentlichte Veranstaltung belegt diese Zeit auch in Ihren anderen Aktionen, damit dort keine Termine gebucht werden.</p>'
        . '</section>';

    $cancelSelect = '<select id="ev-cancel_hours" name="event[cancel_hours]">';
    foreach (CANCEL_OPTIONS as $k => $l) {
        $cancelSelect .= '<option value="' . $k . '"' . ((int) $values['cancel_hours'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    $cancelSelect .= '</select>';
    $html .= '<section class="block"><h2>Plätze, Preis und Anmeldung</h2><div class="grid4">'
        . $field('capacity', 'Plätze', $input('capacity', 'number', ' min="1" max="1000" required'), $taken > 0 ? "Belegt: $taken" : '')
        . $field('max_persons', 'Personen je Anmeldung', $input('max_persons', 'number', ' min="1" max="20" required'), 'Höchstens so viele Personen kann jemand auf einmal anmelden.')
        . $field('price', 'Preis pro Person (€)', $input('price', 'text', ' inputmode="decimal"'), Payments::active() ? '0 = kostenfrei. Mit Preis melden sich Teilnehmer nur mit Online-Zahlung an' . (Payments::testMode() ? ' (Testmodus)' : '') . '.' : '0 = kostenfrei. Online-Zahlung ist nicht eingerichtet (Nutzerverwaltung → Einstellungen); den Zahlungsweg dann im Bestätigungstext nennen.')
        . $field('price_note', 'Im Preis enthalten (optional)', $input('price_note', 'text', ' maxlength="200" placeholder="z. B. Unterlagen und Getränk"'))
        . $field('deadline_date', 'Anmeldeschluss (optional)', $input('deadline_date', 'date'), 'Ohne Angabe: bis Beginn.')
        . $field('cancel_hours', 'Online-Absage durch Teilnehmer', $cancelSelect)
        . '</div></section>';

    $html .= '<section class="block"><h2>Ablauf und Referenten (optional)</h2><div class="grid2">'
        . $field('agenda', 'Ablauf', $text('agenda', 6, "18:45 Einlass\n19:00 Begrüßung\n20:30 Ihre Fragen"), 'Eine Zeile je Programmpunkt, Uhrzeit zuerst.')
        . $field('speakers', 'Referenten', $text('speakers', 6, 'Vorname Nachname | Rolle'), 'Eine Zeile je Person: Name | Rolle.')
        . '</div></section>';

    $html .= fields_block($fields, 'Name, E-Mail-Adresse und Anzahl Personen werden immer abgefragt. Hier legen Sie weitere Fragen an, z. B. zur Situation der Teilnehmer.', false);

    $html .= '<section class="block"><h2>Bestätigung und Benachrichtigung</h2>'
        . $field('confirmation', 'Zusatztext für Bestätigungsseite und -mail (optional)', $text('confirmation', 3, 'z. B. Bitte bringen Sie Ihre Unterlagen mit. Bezahlung vor Ort in bar oder mit Karte.'))
        . $field('notification', 'Weitere Empfänger für Anmeldungen und Absagen (optional, mehrere mit Komma)', $input('notification'), 'Sie selbst erhalten jede Anmeldung ohnehin an die E-Mail-Adresse Ihres Kontos.')
        . template_select((int) ($values['template_id'] ?? 0))
        . '</section>';

    $html .= '<div class="toolbar"><button type="submit" name="save" value="1" class="btn primary">Speichern</button>';
    if ($id && !$form) {
        $html .= '<button type="submit" name="duplicate" value="1" class="btn" formnovalidate>Duplizieren</button>';
        if (!$cancelled) {
            $html .= '<button type="submit" name="cancel_event" value="1" class="btn danger" formnovalidate data-confirm="Veranstaltung wirklich absagen? Alle '
                . $taken . ' angemeldeten Personen werden storniert und per E-Mail informiert. Das lässt sich nicht rückgängig machen.">Veranstaltung absagen</button>';
        }
        $html .= '<button type="submit" name="delete" value="1" class="btn danger" formnovalidate data-confirm="Veranstaltung wirklich löschen?">Löschen</button>';
    }
    $html .= '</div></form>';
    admin_page($title, $html, 'event_types');
}
