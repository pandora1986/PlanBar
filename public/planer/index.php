<?php
declare(strict_types=1);

/*
 * Terminplaner für Mitarbeiter: eigene Aktionen (Zeitfenster, Pflichtfelder, Kalender), Buchungen, Profil.
 * Anmeldung mit dem Mitarbeiterkonto aus der Nutzerverwaltung (/admin/). Jeder sieht nur seine eigenen Aktionen.
 */

const PB_AREA = 'planner';
require __DIR__ . '/../../src/bootstrap.php';
security_header(true);
Auth::session('planner');

$s = (string) ($_GET['s'] ?? 'event_types');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) {
    check_csrf();
}

// ---------------------------------------------------------------- Anmeldung
if (!Auth::loggedIn()) {
    $errors = '';
    if ($post && $s === 'login') {
        $account = User::byUsername((string) ($_POST['user'] ?? ''));
        $pw = (string) ($_POST['password'] ?? '');
        if (($locked = Auth::locked()) !== null) {
            $errors = $locked;
        } elseif ($account && (int) $account['active'] === 1 && $account['password_hash'] !== '' && password_verify($pw, $account['password_hash'])) {
            Auth::login(['user_id' => (int) $account['id'], 'display_name' => $account['name']]);
            reset_throttle('login');
            $change = ['last_login' => time()];
            if (password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT)) {
                $change['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            }
            Db::update('users', (int) $account['id'], $change);
            redirect('./');
        } else {
            $errors = Auth::failedAttempt();
        }
    }
    admin_page('Anmelden', Auth::form('Terminplaner', $errors, 'Anmeldung für Mitarbeiter mit Ihrer E-Mail-Adresse. Ihre Zugangsdaten erhalten Sie von der Verwaltung.', 'E-Mail-Adresse'));
    exit;
}
if ($s === 'logout' && $post) {
    Auth::logout();
}

// Konto bei jedem Aufruf prüfen: gesperrte oder gelöschte Konten werden abgemeldet
$me = User::find((int) ($_SESSION['user_id'] ?? 0));
if (!$me || (int) $me['active'] !== 1) {
    $_SESSION = [];
    session_destroy();
    redirect('./');
}
$_SESSION['display_name'] = $me['name'];
$_SESSION['must_change_password'] = (int) $me['must_change_password'] === 1;
define('ME', (int) $me['id']);

/** Aktion nur laden, wenn sie dem angemeldeten Mitarbeiter gehört. */
function own_event_type(int $id): ?array
{
    return Db::one('SELECT * FROM event_types WHERE id = ? AND user_id = ?', [$id, ME]);
}

function not_found(string $active = 'event_types'): never
{
    http_response_code(404);
    admin_page('Nicht gefunden', '<p>Nicht gefunden.</p><p><a href="./">Zur Übersicht</a></p>', $active);
    exit;
}

// ---------------------------------------------------------------- Profil
if ($s === 'profile' && $post) {
    if (isset($_POST['data'])) {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            message('error', 'Bitte einen Namen angeben.');
        } else {
            Db::update('users', ME, ['name' => mb_substr($name, 0, 120)]);
            message('ok', 'Persönliche Daten gespeichert.');
        }
    } elseif (isset($_POST['password'])) {
        $new = (string) ($_POST['new'] ?? '');
        if (!password_verify((string) ($_POST['current'] ?? ''), $me['password_hash'])) {
            message('error', 'Das aktuelle Passwort ist falsch.');
        } elseif (($f = User::passwordErrors($new)) !== null) {
            message('error', $f);
        } elseif ($new !== (string) ($_POST['repeat'] ?? '')) {
            message('error', 'Die beiden neuen Passwörter stimmen nicht überein.');
        } elseif (password_verify($new, $me['password_hash'])) {
            message('error', 'Bitte ein anderes als das bisherige Passwort wählen.');
        } else {
            Db::update('users', ME, ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'must_change_password' => 0]);
            session_regenerate_id(true);
            message('ok', 'Passwort geändert.');
            redirect('./');
        }
    } elseif (isset($_POST['caldav']) || isset($_POST['test_caldav'])) {
        $user = trim((string) ($_POST['caldav_user'] ?? ''));
        $password = trim((string) ($_POST['caldav_password'] ?? ''));
        $target = trim((string) ($_POST['calendar_url'] ?? ''));
        $others = trim(str_replace("\r\n", "\n", (string) ($_POST['conflict_urls'] ?? '')));
        $global = (string) config()['caldav']['user'] !== '';
        $errors = calendar_url_errors($target, $others);
        if ($user === '' && ($password !== '' || $me['caldav_user'] !== '')) {
            $errors[] = 'Bitte den Benutzernamen für den Kalender angeben.';
        } elseif ($user !== '' && $password === '' && $me['caldav_password'] === '') {
            $errors[] = 'Bitte ein App-Passwort angeben.';
        } elseif ($user !== '' && !User::encryptionReady()) {
            $errors[] = 'Der Kalender-Zugang kann nicht gespeichert werden: In config.php fehlt der „secret_key“. Bitte an die Verwaltung wenden.';
        }
        if ($errors) {
            foreach ($errors as $f) {
                message('error', $f);
            }
            $_SESSION['calendar_form'] = ['calendar_url' => $target, 'conflict_urls' => $others, 'caldav_user' => $user];
        } else {
            $data = ['calendar_url' => $target, 'conflict_urls' => $others];
            if ($user !== '') {
                $data['caldav_user'] = $user;
                if ($password !== '') {
                    $data['caldav_password'] = User::encrypt($password);
                }
            }
            Db::update('users', ME, $data);
            message('ok', 'Kalender gespeichert.');
            if (($target !== '' || $others !== '') && $user === '' && !$global) {
                message('warning', 'Ohne Kalender-Zugang (Benutzername und App-Passwort) kann der Terminplaner die Kalender nicht erreichen.');
            }
            if (isset($_POST['test_caldav'])) {
                $urls = Booking::calendar(['calendar_mode' => 'own', 'calendar_url' => $target, 'conflict_urls' => $others]);
                if (!$urls) {
                    message('warning', 'Zum Testen fehlt eine Kalender-Adresse.');
                }
                foreach ($urls as $i => $url) {
                    try {
                        $name = CalDav::forEventType(['user_id' => ME], $url)->validate();
                        message('ok', ($i === 0 && $target !== '' ? 'Zielkalender' : 'Weiterer Kalender') . ' „' . $name . '“ ist erreichbar' . ($i === 0 && $target !== '' ? ' und beschreibbar.' : '.'));
                    } catch (Throwable $e) {
                        message('error', ($i === 0 && $target !== '' ? 'Zielkalender' : 'Weiterer Kalender') . ': ' . $e->getMessage());
                    }
                }
            }
        }
    } elseif (isset($_POST['remove_caldav'])) {
        Db::update('users', ME, ['caldav_user' => '', 'caldav_password' => '']);
        message('ok', 'Kalender-Zugang entfernt.');
    }
    redirect('?s=profile');
}

// Solange ein neues Passwort verlangt wird, nur die Profilseite
if ($_SESSION['must_change_password'] && $s !== 'profile') {
    redirect('?s=profile');
}

if ($s === 'profile') {
    $forced = $_SESSION['must_change_password'];
    $passwordForm = '<form method="post" action="?s=profile" class="block">' . csrf_field() . '<h2>Passwort ändern</h2>'
        . '<div class="grid2"><div class="field"><label for="current">' . ($forced ? 'Vorläufiges Passwort' : 'Aktuelles Passwort') . '</label><input type="password" id="current" name="current" autocomplete="current-password" required></div><div></div>'
        . '<div class="field"><label for="new">Neues Passwort</label><input type="password" id="new" name="new" autocomplete="new-password" minlength="' . User::MIN_PASSWORD . '" required><p class="help">Mindestens ' . User::MIN_PASSWORD . ' Zeichen.</p></div>'
        . '<div class="field"><label for="repeat">Neues Passwort wiederholen</label><input type="password" id="repeat" name="repeat" autocomplete="new-password" required></div></div>'
        . '<div class="button-row"><button class="btn primary" name="password" value="1">Passwort ändern</button></div></form>';
    if ($forced) {
        admin_page('Neues Passwort', '<div class="alert warning">Willkommen, ' . e($me['name']) . '! Bitte legen Sie vor dem ersten Arbeiten ein eigenes Passwort fest.</div>' . $passwordForm, 'profile');
        exit;
    }

    $accessSaved = $me['caldav_user'] !== '' && $me['caldav_password'] !== '';
    $global = (string) config()['caldav']['user'] !== '';
    $html = '<h1>Profil</h1>'
        . '<form method="post" action="?s=profile" class="block">' . csrf_field() . '<h2>Persönliche Daten</h2><div class="grid2">'
        . '<div class="field"><label for="name">Name</label><input id="name" name="name" value="' . e($me['name']) . '" required maxlength="120"></div>'
        . '<div class="field"><span class="label">E-Mail-Adresse</span><p><strong>' . e($me['email'] !== '' ? $me['email'] : $me['username']) . '</strong></p>'
        . '<p class="help">Ihr Anmeldename. An diese Adresse kommt jede Buchung und Absage Ihrer Aktionen. Ändern kann sie die Verwaltung.</p></div>'
        . '</div>'
        . '<div class="button-row"><button class="btn primary" name="data" value="1">Speichern</button></div></form>';

    $form = ($_SESSION['calendar_form'] ?? []) + ['calendar_url' => $me['calendar_url'], 'conflict_urls' => $me['conflict_urls'], 'caldav_user' => $me['caldav_user']];
    unset($_SESSION['calendar_form']);
    $html .= '<form method="post" action="?s=profile" class="block">' . csrf_field() . '<h2>Kalender (CalDAV)</h2>'
        . '<p class="help">In Ihren Zielkalender trägt der Terminplaner gebuchte Termine ein. Einträge dort und in den weiteren Kalendern blockieren die Zeit, '
        . 'damit niemand einen Termin bucht, an dem Sie schon verplant sind. Das gilt für alle Ihre Aktionen, außer Sie wählen in einer Aktion etwas anderes.</p>'
        . '<div class="field"><label for="calendar_url">CalDAV-Adresse des Zielkalenders</label><input id="calendar_url" name="calendar_url" value="' . e($form['calendar_url']) . '" placeholder="https://cloud.example.de/remote.php/dav/calendars/benutzer/termine/">'
        . '<p class="help">Bei Nextcloud: Kalender → „…“ beim Kalender → „Interne Adresse kopieren“. Leer lassen, wenn Termine nur hier gespeichert werden sollen.</p></div>'
        . '<div class="field"><label for="conflict_urls">Weitere Kalender, die belegte Zeiten liefern (optional, eine Adresse pro Zeile)</label><textarea id="conflict_urls" name="conflict_urls" rows="2">' . e($form['conflict_urls']) . '</textarea>'
        . '<p class="help">Zum Beispiel Ihr persönlicher Kalender. Daraus wird nur gelesen.</p></div>'
        . '<h3>Zugang</h3>'
        . '<p class="help">Bei Nextcloud legen Sie unter <em>Persönliche Einstellungen → Sicherheit</em> ein App-Passwort an („Neues App-Passwort erstellen“) und tragen es hier ein; Ihr normales Nextcloud-Passwort wird nicht benötigt. '
        . 'Bei anderen CalDAV-Servern tragen Sie den dort vorgesehenen Benutzernamen und das Passwort bzw. App-Passwort ein.</p>';
    if (!User::encryptionReady()) {
        $html .= '<div class="alert warning">Die Speicherung ist noch nicht eingerichtet (in config.php fehlt der „secret_key“). Bitte wenden Sie sich an die Verwaltung.</div>';
    }
    $html .= '<p>Status: ' . ($accessSaved
            ? '<span class="badge-green">hinterlegt</span> für Benutzer <strong>' . e($me['caldav_user']) . '</strong>'
            : ($global ? '<span class="badge-grey">nicht hinterlegt</span> – es wird der zentrale Zugang verwendet.' : '<span class="badge-red">nicht hinterlegt</span> – Termine können nicht in den Kalender eingetragen werden.')) . '</p>'
        . '<div class="grid2"><div class="field"><label for="caldav_user">Benutzername</label><input id="caldav_user" name="caldav_user" value="' . e($form['caldav_user']) . '" autocomplete="off"></div>'
        . '<div class="field"><label for="caldav_password">Passwort bzw. App-Passwort</label><input type="password" id="caldav_password" name="caldav_password" autocomplete="new-password" placeholder="' . ($accessSaved ? '•••••••• (unverändert lassen)' : '') . '"><p class="help">Wird verschlüsselt gespeichert und nie wieder angezeigt.</p></div></div>'
        . '<div class="button-row"><button class="btn primary" name="caldav" value="1">Speichern</button>'
        . '<button class="btn" name="test_caldav" value="1">Speichern und testen</button>'
        . ($accessSaved ? '<button class="btn danger" name="remove_caldav" value="1" formnovalidate data-confirm="Kalender-Zugang wirklich entfernen? Die Kalender-Adressen bleiben eingetragen.">Zugang entfernen</button>' : '')
        . '</div></form>';
    $html .= $passwordForm;
    admin_page('Profil', $html, 'profile');
    exit;
}

// ---------------------------------------------------------------- Hilfen
function number_field(string $name, string $label, int|string $value, int $min, int $max, string $unit = '', string $help = ''): string
{
    $input = '<input type="number" id="' . e($name) . '" name="type[' . e($name) . ']" value="' . e($value) . '" min="' . $min . '" max="' . $max . '" required>'
        . '<span class="unit">' . e($unit) . '</span>';
    return setting_row($name, $label, $input, $help);
}

/** Eine Einstellung pro Zeile: Bezeichnung · Eingabe · Erklärung */
function setting_row(string $id, string $label, string $input, string $help): string
{
    return '<div class="setting-row"><label for="' . e($id) . '">' . e($label) . '</label>'
        . '<div class="setting-input">' . $input . '</div>'
        . '<p class="explanation">' . e($help) . '</p></div>';
}

function slug_from(string $title): string
{
    $s = mb_strtolower($title);
    $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return substr(trim($s, '-'), 0, 60);
}

function period_text(int $eventTypeId): string
{
    $window = Db::one('SELECT MIN(date_from) AS first_date, MAX(date_to) AS last_date FROM time_windows WHERE event_type_id = ?', [$eventTypeId]);
    if (!$window || !$window['first_date']) {
        return '<span class="muted">keine Zeitfenster</span>';
    }
    $text = $window['first_date'] === $window['last_date'] ? date_de($window['first_date']) : date_de($window['first_date']) . ' – ' . date_de($window['last_date']);
    $past = $window['last_date'] < local(time())->format('Y-m-d');
    return e($text) . ($past ? ' <span class="badge-grey">vorbei</span>' : '');
}

/** Zeile der Aktionsübersicht für eine Veranstaltung. */
function event_row(array $type): string
{
    $taken = (int) $type['persons'];
    $capacity = max(1, (int) $type['ev_capacity']);
    $status = match (true) {
        $type['ev_status'] === 'cancelled' => '<span class="badge-red">abgesagt</span>',
        (int) $type['ev_end'] <= time() => '<span class="badge-grey">vorbei</span>',
        $type['ev_status'] === 'published' => '<span class="badge-green">veröffentlicht</span>',
        default => '<span class="badge-grey">Entwurf</span>',
    };
    return '<tr><td><span class="muted">Veranstaltung</span><br><a href="?s=event&amp;id=' . $type['id'] . '"><strong>' . e($type['title']) . '</strong></a><br>'
        . ($type['ev_status'] !== 'draft' ? '<a class="link-small" href="' . e(event_type_url($type)) . '" target="_blank" rel="noopener">' . e(event_type_url($type)) . '</a>' : '') . '</td>'
        . '<td>' . e(date_de(local((int) $type['ev_start'])->format('Y-m-d'))) . '<br><span class="muted">' . e(timeOfDay((int) $type['ev_start'])) . ' Uhr</span></td>'
        . '<td><a href="?s=bookings&amp;event_type=' . $type['id'] . '&amp;filter=all">' . $taken . ' von ' . $capacity . ' Plätzen</a>'
        . '<span class="occupancy"><span class="bar"><i style="width:' . min(100, (int) round($taken * 100 / $capacity)) . '%"></i></span></span></td>'
        . '<td>' . $status . '</td>'
        . '<td class="actions-cell"><a class="btn small" href="?s=event&amp;id=' . $type['id'] . '">Bearbeiten</a></td></tr>';
}

const EVENT_TYPE_DEFAULTS = [
    'id' => 0, 'title' => '', 'slug' => '', 'intro' => '', 'location' => '', 'duration' => 30, 'interval' => 30, 'buffer' => 0,
    'lead_time' => 12, 'seats' => 1, 'cancel_hours' => 24, 'calendar_mode' => 'profile', 'calendar_url' => '', 'conflict_urls' => '', 'notification' => '',
    'confirmation' => '', 'active' => 1, 'template_id' => null,
];

/** Auswahlfeld für das Design der Buchungsseite. */
function template_select(int $selected): string
{
    $templates = Templates::all();
    $h = '<div class="field"><label for="template_id">Design der Buchungsseite</label><select id="template_id" name="type[template_id]">'
        . '<option value="">Standard (Farbe und Logo aus den globalen Einstellungen)</option>';
    $description = '';
    foreach ($templates as $v) {
        $h .= '<option value="' . $v['id'] . '"' . ($v['id'] === $selected ? ' selected' : '') . '>' . e($v['name']) . '</option>';
        if ($v['id'] === $selected) {
            $description = $v['description'];
        }
    }
    $h .= '</select><p class="help">' . ($description !== '' ? e($description) . ' ' : '')
        . ($templates ? 'Die Vorlagen legt die Verwaltung in der Nutzerverwaltung an. Nach dem Speichern zeigt „Buchungsseite öffnen“ das Ergebnis.' : 'Noch keine Vorlagen angelegt – das macht die Verwaltung in der Nutzerverwaltung.')
        . '</p></div>';
    return $h;
}

/** Kalender prüfen und Ergebnis als Meldungen liefern. */
/** @return list<string> Fehlermeldungen zu Kalender-Adressen (Zielkalender und weitere, eine pro Zeile) */
function calendar_url_errors(string $target, string $others): array
{
    $errors = [];
    foreach (array_merge([$target], preg_split('/\R/', $others)) as $u) {
        if (trim($u) !== '' && !preg_match('~^https?://\S+$~i', trim($u))) {
            $errors[] = 'Ungültige Kalender-Adresse: ' . $u;
        }
    }
    return $errors;
}

function test_calendar(array $eventType): array
{
    $result = [];
    try {
        [$user, , $origin] = User::caldavAccess(ME);
        if ($user === '') {
            $result[] = ['warning', 'Kein Kalender-Zugang hinterlegt. Bitte unter „Profil“ Benutzername und Passwort des Kalenders eintragen.'];
        } elseif ($origin === 'config') {
            $result[] = ['warning', 'Sie haben keinen eigenen Kalender-Zugang hinterlegt, es wird der zentrale Zugang verwendet.'];
        }
    } catch (Throwable $e) {
        $result[] = ['error', $e->getMessage()];
    }
    $urls = Booking::calendar($eventType);
    if (!$urls) {
        $result[] = ['warning', ($eventType['calendar_mode'] ?? 'profile') === 'profile'
            ? 'In Ihrem Profil ist noch kein Kalender eingetragen: Termine werden nur hier gespeichert, nicht in einem Kalender.'
            : 'Kein Kalender gewählt: Termine werden nur hier gespeichert, nicht in einem Kalender.'];
    } elseif (Booking::targetCalendar($eventType) === '') {
        $result[] = ['warning', 'Kein Zielkalender: Kalender liefern belegte Zeiten, gebuchte Termine werden aber nicht eingetragen.'];
    }
    foreach ($urls as $i => $url) {
        try {
            $name = CalDav::forEventType(['user_id' => ME], $url)->validate();
            $result[] = ['ok', ($i === 0 ? 'Zielkalender' : 'Konfliktkalender') . ' „' . $name . '“ erreichbar.'];
        } catch (Throwable $e) {
            $result[] = ['error', ($i === 0 ? 'Zielkalender' : 'Konfliktkalender') . ': ' . $e->getMessage()];
        }
    }
    return $result;
}

/**
 * Felder aus dem Formular (fe[…]) lesen und prüfen. Fehlermeldungen werden an $errors angehängt.
 * @return list<array>
 */
function read_fields(array &$errors): array
{
    $fields = [];
    foreach (array_values((array) ($_POST['fields'] ?? [])) as $rowIndex => $in) {
        $f = [
            'id' => (int) ($in['id'] ?? 0),
            'label' => trim((string) ($in['label'] ?? '')),
            'type' => (string) ($in['type'] ?? 'text'),
            'step' => (string) ($in['step'] ?? 'data'),
            'options' => trim(str_replace("\r\n", "\n", (string) ($in['options'] ?? ''))),
            'note' => trim(str_replace("\r\n", "\n", (string) ($in['note'] ?? ''))),
            'required' => !empty($in['required']) ? 1 : 0,
            'sort_order' => (int) ($in['sort_order'] ?? 0),
        ];
        if (!empty($in['delete']) || ($f['id'] === 0 && $f['label'] === '')) {
            continue;
        }
        $row = 'Feld ' . ($rowIndex + 1) . ': ';
        if ($f['label'] === '') {
            $errors[] = $row . 'Bitte eine Bezeichnung angeben.';
        }
        if (!isset(Fields::TYPES[$f['type']])) {
            $f['type'] = 'text';
        }
        if (!isset(Fields::STEPS[$f['step']])) {
            $f['step'] = 'data';
        }
        if (in_array($f['type'], Fields::WITH_OPTIONS, true) && !Fields::options($f)) {
            $errors[] = $row . '„' . $f['label'] . '“ braucht mindestens eine Auswahlmöglichkeit (eine pro Zeile).';
        }
        if ($f['type'] === 'note') {
            $f['required'] = 0;
        }
        $fields[] = $f;
    }
    return $fields;
}

/** Felder einer Aktion speichern; nicht mehr enthaltene Felder werden gelöscht. Läuft in der Transaktion des Aufrufers. */
function save_fields(int $id, array $fields): void
{
    $keep = [];
    foreach ($fields as $i => $f) {
        $d = ['event_type_id' => $id, 'sort_order' => $f['sort_order'] ?: ($i + 1) * 10, 'step' => $f['step'], 'type' => $f['type'],
            'label' => $f['label'], 'options' => $f['options'], 'required' => $f['required'], 'note' => $f['note']];
        if ($f['id'] > 0 && Db::value('SELECT 1 FROM fields WHERE id = ? AND event_type_id = ?', [$f['id'], $id])) {
            Db::update('fields', $f['id'], $d);
            $keep[] = $f['id'];
        } else {
            $keep[] = Db::insert('fields', $d);
        }
    }
    $placeholder = $keep ? implode(',', array_map('intval', $keep)) : '0';
    Db::execute("DELETE FROM fields WHERE event_type_id = ? AND id NOT IN ($placeholder)", [$id]);
}

/**
 * Eingabekarte für ein Feld. $withStep = false blendet „Abfrage“ aus (Veranstaltungen haben keine Terminauswahl).
 * $inNoscript: Karte steht selbst in <noscript> (Ersatz ohne JavaScript), dann ohne inneres <noscript> – verschachtelt
 * würde das äußere mit JavaScript zu früh enden.
 */
function field_card(string $i, array $f, bool $withStep = true, bool $inNoscript = false): string
{
    $order = '<label class="sort-order">Reihenfolge <input type="number" name="fields[' . $i . '][sort_order]" value="' . (int) ($f['sort_order'] ?? 0) . '" min="0" max="9999"></label>';
    $types = '';
    foreach (Fields::TYPES as $k => $l) {
        $types .= '<option value="' . $k . '"' . ($k === ($f['type'] ?? 'text') ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    $steps = '';
    foreach (Fields::STEPS as $k => $l) {
        $steps .= '<option value="' . $k . '"' . ($k === ($f['step'] ?? 'data') ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    $withOptions = in_array($f['type'] ?? 'text', Fields::WITH_OPTIONS, true);
    return '<div class="field-card" data-field>'
        . '<input type="hidden" name="fields[' . $i . '][id]" value="' . (int) ($f['id'] ?? 0) . '">'
        . '<div class="grid4">'
        . '<div class="field ' . ($withStep ? 'span2' : 'span3') . '"><label>Bezeichnung / Frage</label><input name="fields[' . $i . '][label]" value="' . e($f['label'] ?? '') . '" placeholder="z. B. Wohnungsnummer"></div>'
        . '<div class="field"><label>Typ</label><select name="fields[' . $i . '][type]" data-type>' . $types . '</select></div>'
        . ($withStep
            ? '<div class="field"><label>Abfrage</label><select name="fields[' . $i . '][step]">' . $steps . '</select></div>'
            : '<input type="hidden" name="fields[' . $i . '][step]" value="data">')
        . '</div>'
        . '<div class="field" data-options' . ($withOptions ? '' : ' hidden') . '><label>Auswahlmöglichkeiten (eine pro Zeile)</label><textarea name="fields[' . $i . '][options]" rows="3">' . e($f['options'] ?? '') . '</textarea></div>'
        . '<div class="field"><label>Hinweis unter der Frage (optional)</label><input name="fields[' . $i . '][note]" value="' . e($f['note'] ?? '') . '"></div>'
        . '<div class="field-card-footer">'
        . '<label class="toggle"><input type="checkbox" name="fields[' . $i . '][required]" value="1"' . (!empty($f['required']) ? ' checked' : '') . '> Pflichtfeld</label>'
        // Mit JavaScript per Ziehen (Anfasser) bzw. Pfeiltasten sortiert, ohne JavaScript über die Zahl (gleicher Name, das Zahlenfeld kommt zuletzt und gilt)
        . ($inNoscript ? $order
            : '<button type="button" class="drag-handle" data-drag hidden title="Ziehen zum Verschieben (oder Pfeiltasten)" aria-label="Feld verschieben – mit Pfeiltasten nach oben oder unten">'
            . '<span aria-hidden="true">⠿</span> Verschieben</button>'
            . '<input type="hidden" name="fields[' . $i . '][sort_order]" value="' . (int) ($f['sort_order'] ?? 0) . '" data-position>'
            . '<noscript>' . $order . '</noscript>')
        . '<label class="remove"><input type="checkbox" name="fields[' . $i . '][delete]" value="1"> entfernen</label>'
        . '</div></div>';
}

/** Abschnitt „Abgefragte Angaben“ mit allen Feldkarten. */
function fields_block(array $fields, string $help, bool $withStep = true): string
{
    $html = '<section class="block"><h2>Abgefragte Angaben</h2><p class="help">' . e($help) . '</p>'
        . '<p class="help" data-sort-hint aria-live="polite"></p><div data-rows="fields" data-sortable>';
    $i = 0;
    foreach ($fields as $f) {
        $html .= field_card((string) $i++, $f, $withStep);
    }
    return $html . '</div><template id="template-fields">' . field_card('__I__', ['required' => 1, 'step' => 'data'], $withStep) . '</template>'
        . '<button type="button" class="btn small" data-add="fields">+ Feld hinzufügen</button>'
        . '<noscript>' . field_card((string) $i, ['required' => 1], $withStep, true) . '</noscript></section>';
}

/** Kopie einer eigenen Aktion (inaktiv, mit Zeitfenstern, Feldern und ggf. Veranstaltungsdaten als Entwurf). @return int neue ID */
function duplicate_event_type(int $id): int
{
    $orig = own_event_type($id) ?? not_found();
    $pdo = Db::pdo();
    $pdo->beginTransaction();
    $new = $orig;
    unset($new['id']);
    $new['title'] .= ' (Kopie)';
    $base = substr($orig['slug'], 0, 50) . '-kopie';
    $new['slug'] = $base;
    for ($i = 2; Db::value('SELECT 1 FROM event_types WHERE slug = ?', [$new['slug']]); $i++) {
        $new['slug'] = $base . '-' . $i;
    }
    $new['active'] = 0;
    $new['created'] = time();
    $newId = Db::insert('event_types', $new);
    foreach (Booking::timeWindows($id) as $window) {
        unset($window['id']);
        $window['event_type_id'] = $newId;
        Db::insert('time_windows', $window);
    }
    foreach (Fields::forEventType($id) as $f) {
        unset($f['id']);
        $f['event_type_id'] = $newId;
        Db::insert('fields', $f);
    }
    if ($event = Event::load($id)) {
        $event['event_type_id'] = $newId;
        $event['status'] = 'draft';
        $event['updated'] = time();
        $event['image'] = Event::copyImage($event['image'], $newId);
        Db::insert('events', $event);
    }
    $pdo->commit();
    return $newId;
}

// ---------------------------------------------------------------- Veranstaltungen
if ($s === 'event') {
    require __DIR__ . '/../../src/planner_event.php';
    planner_event_page($post ? planner_event_save() : null);
    exit;
}

// ---------------------------------------------------------------- Aktionen speichern/duplizieren/löschen
if ($s === 'event_type' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && (own_event_type($id)['kind'] ?? 'appointment') !== 'appointment') {
        not_found();
    }
    $input = (array) ($_POST['type'] ?? []);
    $type = EVENT_TYPE_DEFAULTS;
    foreach (['title', 'slug', 'intro', 'location', 'calendar_url', 'conflict_urls', 'notification', 'confirmation'] as $k) {
        $type[$k] = trim(str_replace("\r\n", "\n", (string) ($input[$k] ?? '')));
    }
    foreach (['duration', 'interval', 'buffer', 'lead_time', 'seats', 'cancel_hours'] as $k) {
        $type[$k] = (int) ($input[$k] ?? EVENT_TYPE_DEFAULTS[$k]);
    }
    $type['active'] = isset($input['active']) ? 1 : 0;
    $type['calendar_mode'] = in_array($input['calendar_mode'] ?? '', Booking::CALENDAR_MODES, true) ? $input['calendar_mode'] : 'profile';
    if ($type['calendar_mode'] !== 'own') {
        $type['calendar_url'] = $type['conflict_urls'] = '';
    }
    // Gelöschte oder unbekannte Vorlage = Standard-Aussehen
    $templateId = (int) ($input['template_id'] ?? 0);
    $type['template_id'] = $templateId > 0 && Db::value('SELECT 1 FROM templates WHERE id = ?', [$templateId]) ? $templateId : null;
    $type['id'] = $id;
    $type['user_id'] = ME;

    $rows = [];
    foreach ((array) ($_POST['windows'] ?? []) as $window) {
        $days = implode('', array_intersect(['1', '2', '3', '4', '5', '6', '7'], (array) ($window['weekdays'] ?? [])));
        $rows[] = [
            'date_from' => trim((string) ($window['date_from'] ?? '')),
            'date_to' => trim((string) ($window['date_to'] ?? '')),
            'time_from' => trim((string) ($window['time_from'] ?? '')),
            'time_to' => trim((string) ($window['time_to'] ?? '')),
            'weekdays' => $days,
            'delete' => !empty($window['delete']),
        ];
    }
    $fieldErrors = [];
    $fields = read_fields($fieldErrors);

    // Duplizieren
    if (isset($_POST['duplicate']) && $id > 0) {
        $newId = duplicate_event_type($id);
        message('ok', 'Kopie angelegt (noch nicht aktiv). Bitte Titel, Adresse und Zeitfenster anpassen.');
        redirect('?s=event_type&id=' . $newId);
    }

    // Löschen
    if (isset($_POST['delete']) && $id > 0) {
        $count = (int) Db::value('SELECT COUNT(*) FROM bookings WHERE event_type_id = ?', [$id]);
        if ($count > 0) {
            message('error', "Die Aktion hat $count Buchung(en) und kann nicht gelöscht werden. Setzen Sie sie stattdessen auf inaktiv.");
            redirect('?s=event_type&id=' . $id);
        }
        Db::execute('DELETE FROM event_types WHERE id = ?', [$id]);
        message('ok', 'Aktion gelöscht.');
        redirect('?s=event_types');
    }

    // Prüfen
    $errors = [];
    if ($type['title'] === '') {
        $errors[] = 'Bitte einen Titel angeben.';
    }
    if ($type['slug'] === '') {
        $type['slug'] = slug_from($type['title']);
    }
    $type['slug'] = strtolower($type['slug']);
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $type['slug']) || in_array($type['slug'], ['admin', 'assets', 'cancel', 'api', 'planer', 'image'], true)) {
        $errors[] = 'Die Adresse darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten (z. B. „mietergespraeche-2026“).';
    } elseif (Db::value('SELECT 1 FROM event_types WHERE slug = ? AND id <> ?', [$type['slug'], $id])) {
        $errors[] = 'Die Adresse „' . $type['slug'] . '“ ist bereits vergeben.';
    }
    $limits = ['duration' => [5, 720, 'Termindauer'], 'interval' => [5, 720, 'Taktung'], 'buffer' => [0, 240, 'Pufferzeit'],
        'lead_time' => [0, 2160, 'Vorlaufzeit'], 'seats' => [1, 100, 'Plätze je Termin'], 'cancel_hours' => [-1, 720, 'Absagefrist']];
    foreach ($limits as $k => [$min, $max, $label]) {
        if ($type[$k] < $min || $type[$k] > $max) {
            $errors[] = "$label muss zwischen $min und $max liegen.";
        }
    }
    $errors = array_merge($errors, calendar_url_errors($type['calendar_url'], $type['conflict_urls']));
    if ($type['calendar_mode'] === 'own' && trim($type['calendar_url']) === '' && trim($type['conflict_urls']) === '') {
        $errors[] = 'Für „Eigener Kalender“ bitte eine Kalender-Adresse angeben oder „Kalender aus meinem Profil“ wählen.';
    }
    foreach (preg_split('/[\s,;]+/', $type['notification'], -1, PREG_SPLIT_NO_EMPTY) as $m) {
        if (!filter_var($m, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Ungültige E-Mail-Adresse für Benachrichtigungen: ' . $m;
        }
    }
    $timeWindows = [];
    foreach ($rows as $rowIndex => $window) {
        if ($window['delete'] || ($window['date_from'] === '' && $window['date_to'] === '')) {
            continue;
        }
        $row = 'Zeitfenster ' . ($rowIndex + 1) . ': ';
        if ($window['date_to'] === '') {
            $window['date_to'] = $window['date_from'];
        }
        $dateFrom = DateTimeImmutable::createFromFormat('!Y-m-d', $window['date_from']);
        $dateTo = DateTimeImmutable::createFromFormat('!Y-m-d', $window['date_to']);
        $tf = Slots::timeOfDay($window['time_from']);
        $tt = Slots::timeOfDay($window['time_to']);
        if (!$dateFrom || !$dateTo) {
            $errors[] = $row . 'Bitte gültige Daten angeben.';
        } elseif ($dateTo < $dateFrom) {
            $errors[] = $row . 'Das Enddatum liegt vor dem Startdatum.';
        } elseif ($dateFrom->diff($dateTo)->days > 366) {
            $errors[] = $row . 'Höchstens ein Jahr pro Zeitfenster.';
        }
        if (!$tf || !$tt) {
            $errors[] = $row . 'Bitte gültige Uhrzeiten angeben.';
        } elseif ($tt[0] * 60 + $tt[1] <= $tf[0] * 60 + $tf[1]) {
            $errors[] = $row . 'Die Endzeit muss nach der Startzeit liegen.';
        }
        if ($window['weekdays'] === '') {
            $errors[] = $row . 'Bitte mindestens einen Wochentag wählen.';
        }
        if ($tf && $tt) {
            $window['time_from'] = sprintf('%02d:%02d', ...$tf);
            $window['time_to'] = sprintf('%02d:%02d', ...$tt);
        }
        unset($window['delete']);
        $timeWindows[] = $window;
    }
    $errors = [...$errors, ...$fieldErrors];

    if (isset($_POST['calendar_test'])) {
        foreach (test_calendar($type) as [$kind, $text]) {
            $_SESSION['messages'][] = [$kind, $text];
        }
        $GLOBALS['form'] = [$type, $timeWindows ?: array_map(fn ($window) => array_diff_key($window, ['delete' => 1]), $rows), $fields, $errors];
    } elseif ($errors) {
        $GLOBALS['form'] = [$type, $timeWindows, $fields, $errors];
    } else {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $data = array_diff_key($type, ['id' => 1]);
        $data['user_id'] = ME;
        if ($id > 0) {
            Db::update('event_types', $id, $data);
        } else {
            $data['created'] = time();
            $id = Db::insert('event_types', $data);
        }
        Db::execute('DELETE FROM time_windows WHERE event_type_id = ?', [$id]);
        foreach ($timeWindows as $window) {
            Db::insert('time_windows', ['event_type_id' => $id] + $window);
        }
        save_fields($id, $fields);
        $pdo->commit();
        message('ok', 'Gespeichert.');
        redirect('?s=event_type&id=' . $id);
    }
}

// ---------------------------------------------------------------- Buchungen: Aktionen
if ($s === 'bookings' && $post) {
    $b = Db::one('SELECT * FROM bookings WHERE id = ?', [(int) ($_POST['booking'] ?? 0)]);
    $bookingType = $b ? own_event_type((int) $b['event_type_id']) : null;
    if ($b && $bookingType && isset($_POST['cancel']) && $b['status'] === 'confirmed') {
        $paid = Payments::forBooking((int) $b['id']);
        $refund = !empty($_POST['refund']);
        Booking::cancel($b, $bookingType, true, !empty($_POST['notify']), '', $refund);
        $after = $paid && $paid['status'] === 'paid' ? Payments::forBooking((int) $b['id']) : null;
        message($after && $refund && $after['status'] !== 'refunded' ? 'error' : 'ok', 'Termin von ' . $b['name'] . ' abgesagt'
            . (!empty($_POST['notify']) ? ', Kunde wurde per E-Mail informiert' : '')
            . ($after ? ($after['status'] === 'refunded' ? ', ' . Event::priceText((int) $after['refund_cents']) . ' erstattet' : ($refund ? ', Erstattung fehlgeschlagen: ' . $after['job_error'] : ', ohne Erstattung')) : '') . '.');
    } elseif ($b && $bookingType && isset($_POST['retry_invoice']) && ($pay = Payments::forBooking((int) $b['id']))) {
        Payments::retry((int) $pay['id']);
        $pay = Payments::forBooking((int) $b['id']);
        message($pay['job_error'] === '' ? 'ok' : 'error', $pay['job_error'] === '' ? 'Rechnung bzw. Gutschrift erledigt.' : 'Wieder fehlgeschlagen: ' . $pay['job_error']);
    } elseif ($b && $bookingType && isset($_POST['transfer']) && $b['status'] === 'confirmed') {
        $ok = Booking::toCalendar($b, $bookingType);
        message($ok ? 'ok' : 'error', $ok ? 'Termin wurde in den Kalender eingetragen.' : 'Kalender-Eintrag fehlgeschlagen, Details in der Spalte „Kalender“.');
    }
    redirect('?' . http_build_query(['s' => 'bookings', 'event_type' => $_POST['back_event_type'] ?? '', 'filter' => $_POST['back_filter'] ?? '']));
}


// ---------------------------------------------------------------- Gästeliste einer Veranstaltung (druckfertig)
if ($s === 'guest_list') {
    require __DIR__ . '/../../src/guest_list.php';
    guest_list_page((int) ($_GET['event_type'] ?? 0), ME);
    exit;
}

// ---------------------------------------------------------------- CSV-Export
if ($s === 'export') {
    $eventTypeId = (int) ($_GET['event_type'] ?? 0);
    $rows = Db::all('SELECT b.*, a.title FROM bookings b JOIN event_types a ON a.id = b.event_type_id
        WHERE a.user_id = ?' . ($eventTypeId ? ' AND b.event_type_id = ' . $eventTypeId : '') . ' ORDER BY b.start', [ME]);
    $columns = [];
    foreach ($rows as $window) {
        foreach (Booking::answers($window) as [$label]) {
            $columns[$label] = true;
        }
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="buchungen-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Aktion', 'Datum', 'Beginn', 'Ende', 'Name', 'E-Mail', 'Personen', ...array_keys($columns), 'Status', 'Kalender', 'Gebucht am', 'Zahlung', 'Betrag', 'Rechnung', 'Gutschrift'], ';', '"', '');
    foreach ($rows as $window) {
        $answers = [];
        foreach (Booking::answers($window) as [$label, $value]) {
            $answers[$label] = $value;
        }
        $cell = fn ($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v; // keine Formeln in Excel
        fputcsv($out, array_map($cell, [
            $window['title'], local((int) $window['start'])->format('d.m.Y'), timeOfDay((int) $window['start']), timeOfDay((int) $window['end']), $window['name'], $window['email'], (int) $window['persons'],
            ...array_map(fn ($k) => $answers[$k] ?? '', array_keys($columns)),
            ['confirmed' => 'bestätigt', 'cancelled' => 'abgesagt', 'pending_payment' => 'reserviert (Zahlung läuft)', 'expired' => 'nicht bezahlt'][$window['status']] ?? $window['status'],
            Booking::calendarStatusText($window['calendar_status']), date('d.m.Y H:i', (int) $window['created']),
            ...(($pay = Payments::forBooking((int) $window['id'])) ? [Payments::label($pay)[0], number_format((int) $pay['amount_cents'] / 100, 2, ',', ''), $pay['invoice_number'], $pay['credit_note_number']] : ['', '', '', '']),
        ]), ';', '"', '');
    }
    exit;
}

// ================================================================ Seiten

if ($s === 'event_type') {
    $id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
    if (isset($GLOBALS['form'])) {
        [$type, $timeWindows, $fields, $errors] = $GLOBALS['form'];
    } else {
        $type = $id ? own_event_type($id) : EVENT_TYPE_DEFAULTS;
        if ($type && ($type['kind'] ?? 'appointment') === 'event') {
            redirect('?s=event&id=' . $id);
        }
        if (!$type) {
            http_response_code(404);
            admin_page('Nicht gefunden', '<p>Aktion nicht gefunden.</p>', 'event_types');
            exit;
        }
        $timeWindows = $id ? Booking::timeWindows($id) : [];
        $fields = $id ? Fields::forEventType($id) : [
            ['id' => 0, 'label' => 'Telefonnummer', 'type' => 'tel', 'step' => 'data', 'options' => '', 'note' => 'Für Rückfragen zum Termin.', 'required' => 1, 'sort_order' => 10],
        ];
        $errors = [];
    }

    $timeWindowRow = function (string $i, array $window): string {
        $days = (string) ($window['weekdays'] ?? '12345');
        $html = '<tr class="row"><td><input type="date" name="windows[' . $i . '][date_from]" value="' . e($window['date_from'] ?? '') . '" aria-label="Datum von"></td>'
            . '<td><input type="date" name="windows[' . $i . '][date_to]" value="' . e($window['date_to'] ?? '') . '" aria-label="Datum bis"></td>'
            . '<td><input type="time" name="windows[' . $i . '][time_from]" value="' . e($window['time_from'] ?? '08:00') . '" aria-label="Uhrzeit von" step="300"></td>'
            . '<td><input type="time" name="windows[' . $i . '][time_to]" value="' . e($window['time_to'] ?? '17:00') . '" aria-label="Uhrzeit bis" step="300"></td><td class="weekdays">';
        foreach (PB_WEEKDAYS_SHORT as $n => $short) {
            $html .= '<label><input type="checkbox" name="windows[' . $i . '][weekdays][]" value="' . $n . '"' . (str_contains($days, (string) $n) ? ' checked' : '') . '><span>' . $short . '</span></label>';
        }
        return $html . '</td><td><label class="remove" title="Zeile entfernen"><input type="checkbox" name="windows[' . $i . '][delete]" value="1"> <span>entfernen</span></label></td></tr>';
    };

    $title = $id ? 'Aktion bearbeiten' : 'Neue Aktion';
    $html = '<p><a href="?s=event_types">← Alle Aktionen</a></p><div class="title-row"><h1>' . e($title) . '</h1>';
    if ($id) {
        $html .= '<div class="btn-group"><a class="btn" href="' . e(event_type_url($type)) . '" target="_blank" rel="noopener">Buchungsseite öffnen ↗</a>'
            . '<a class="btn" href="?s=bookings&amp;event_type=' . $id . '">Buchungen</a></div>';
    }
    $html .= '</div>';
    if ($errors) {
        $html .= '<div class="alert error" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $errors)) . '</ul></div>';
    }

    $html .= '<form method="post" action="?s=event_type" class="aktionsformular" id="event-type-form">' . csrf_field()
        . '<input type="hidden" name="id" value="' . (int) $id . '">'
        // Standard-Knopf für die Enter-Taste
        . '<button type="submit" name="save" value="1" class="default-btn" tabindex="-1" aria-hidden="true">Speichern</button>';

    // Grunddaten
    $html .= '<section class="block"><h2>Grunddaten</h2><div class="grid2">'
        . '<div class="field"><label for="title">Titel</label><input id="title" name="type[title]" value="' . e($type['title']) . '" required maxlength="200" placeholder="z. B. Mietergespräche Rodauer Weg 29"></div>'
        . '<div class="field"><label for="slug">Adresse der Buchungsseite</label><div class="with-prefix"><span>' . e(base_url()) . '/</span><input id="slug" name="type[slug]" value="' . e($type['slug']) . '" pattern="[a-z0-9][a-z0-9\-]*" maxlength="80" placeholder="wird aus dem Titel erzeugt"></div></div>'
        . '</div>'
        . '<div class="field"><label for="intro">Einleitungstext</label><textarea id="intro" name="type[intro]" rows="5">' . e($type['intro']) . '</textarea><p class="help">Erscheint oben auf der Buchungsseite. Leerzeile = neuer Absatz, **fett**, Links werden automatisch erkannt.</p></div>'
        . '<div class="grid2"><div class="field"><label for="location">Ort</label><input id="location" name="type[location]" value="' . e($type['location']) . '" placeholder="z. B. In Ihrer Wohnung, Rodauer Weg 29, 93138 Lappersdorf"></div>'
        . '<div class="field"><span class="label">Status</span><label class="toggle"><input type="checkbox" name="type[active]" value="1"' . ((int) $type['active'] ? ' checked' : '') . '> Buchungsseite ist aktiv</label></div></div>'
        . template_select((int) ($type['template_id'] ?? 0))
        . '</section>';

    // Zeitfenster
    $html .= '<section class="block"><h2>Buchbare Zeitfenster</h2>'
        . '<p class="help">Termine werden nur innerhalb dieser Zeiträume angeboten, z. B. 17.01.–19.01., jeweils 08:00–17:00 Uhr. Für eine Mittagspause zwei Zeilen anlegen (08:00–12:00 und 13:00–17:00).</p>'
        . '<div class="table-scroll"><table class="time-windows"><thead><tr><th>Datum von</th><th>Datum bis</th><th>Uhrzeit von</th><th>Uhrzeit bis</th><th>Wochentage</th><th></th></tr></thead><tbody data-rows="windows">';
    $i = 0;
    foreach ($timeWindows as $window) {
        $html .= $timeWindowRow((string) $i++, $window);
    }
    $html .= $timeWindowRow((string) $i++, ['weekdays' => '12345']);
    $html .= '</tbody></table></div>'
        . '<template id="template-windows">' . $timeWindowRow('__I__', ['weekdays' => '12345']) . '</template>'
        . '<button type="button" class="btn small" data-add="windows">+ Zeitfenster</button>'
        . '<div class="settings-list">'
        . number_field('duration', 'Termindauer', $type['duration'], 5, 720, 'Min.', 'Länge eines Termins.')
        . number_field('interval', 'Taktung', $type['interval'], 5, 720, 'Min.', 'Abstand der Startzeiten, z. B. alle 30 Min. Meist gleich der Termindauer.')
        . number_field('buffer', 'Puffer zwischen Terminen', $type['buffer'], 0, 240, 'Min.', 'Freie Zeit vor und nach anderen Terminen, z. B. für den Weg zur nächsten Wohnung.')
        . number_field('lead_time', 'Mindestvorlauf', $type['lead_time'], 0, 2160, 'Std.', 'Wie kurzfristig gebucht werden darf. 12 = frühestens 12 Stunden im Voraus.')
        . number_field('seats', 'Plätze je Termin', $type['seats'], 1, 100, '', '1 = Einzeltermin. Bei mehr Plätzen können mehrere Personen denselben Termin buchen.');
    $cancelSelect = '<select id="cancel_hours" name="type[cancel_hours]">';
    $cancelOptions = [-1 => 'nicht möglich', 0 => 'bis Terminbeginn', 2 => 'bis 2 Std. vorher', 12 => 'bis 12 Std. vorher', 24 => 'bis 24 Std. vorher', 48 => 'bis 48 Std. vorher', 72 => 'bis 3 Tage vorher', 168 => 'bis 1 Woche vorher'];
    if (!isset($cancelOptions[(int) $type['cancel_hours']])) {
        $cancelOptions[(int) $type['cancel_hours']] = 'bis ' . (int) $type['cancel_hours'] . ' Std. vorher';
    }
    foreach ($cancelOptions as $k => $l) {
        $cancelSelect .= '<option value="' . $k . '"' . ((int) $type['cancel_hours'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    $cancelSelect .= '</select>';
    $html .= setting_row('cancel_hours', 'Online-Absage', $cancelSelect, 'Bis wann Kunden über den Link in der Bestätigungsmail selbst absagen können.')
        . '</div></section>';

    // Felder
    $html .= fields_block($fields, 'Name und E-Mail-Adresse werden immer abgefragt. Hier legen Sie weitere Felder an. Felder „Vor der Terminauswahl“ erscheinen auf einer eigenen Fragen-Seite vor dem Kalender (z. B. Art des Termins).');

    // Kalender & Benachrichtigung
    $profileTarget = trim((string) $me['calendar_url']);
    $mode = in_array($type['calendar_mode'] ?? '', Booking::CALENDAR_MODES, true) ? $type['calendar_mode'] : 'profile';
    $radio = fn (string $value, string $label, string $help) => '<label class="choice-option"><input type="radio" name="type[calendar_mode]" id="calendar_mode_' . $value . '" value="' . $value . '"'
        . ($mode === $value ? ' checked' : '') . '><span><strong>' . $label . '</strong><br><span class="help">' . $help . '</span></span></label>';
    $html .= '<section class="block calendar-choice"><h2>Kalender (CalDAV)</h2><div class="choice">'
        . $radio('profile', 'Kalender aus meinem Profil', $profileTarget !== ''
            ? 'Gebuchte Termine kommen in <strong>' . e($profileTarget) . '</strong>, Einträge dort und in Ihren weiteren Kalendern blockieren die Zeit. Ändern unter <a href="?s=profile">Profil</a>.'
            : 'Im <a href="?s=profile">Profil</a> ist noch kein Kalender eingetragen. Bis dahin werden Termine nur in dieser Anwendung gespeichert.')
        . $radio('none', 'Kein Kalender', 'Termine werden nur in dieser Anwendung gespeichert, belegte Zeiten aus Kalendern werden nicht berücksichtigt.')
        . $radio('own', 'Eigener Kalender nur für diese Aktion', 'Selten nötig, z. B. wenn diese Aktion einen gemeinsamen Kalender nutzt. Verbunden wird über Ihren Kalender-Zugang aus dem Profil.')
        . '</div><div class="calendar-own">'
        . '<div class="field"><label for="calendar_url">CalDAV-Adresse des Zielkalenders</label><input id="calendar_url" name="type[calendar_url]" value="' . e($type['calendar_url']) . '" placeholder="https://cloud.example.de/remote.php/dav/calendars/benutzer/termine/"></div>'
        . '<div class="field"><label for="conflict_urls">Weitere Kalender, die belegte Zeiten liefern (optional, eine Adresse pro Zeile)</label><textarea id="conflict_urls" name="type[conflict_urls]" rows="2">' . e($type['conflict_urls']) . '</textarea></div>'
        . '</div>'
        . '<button type="submit" name="calendar_test" value="1" class="btn small" formnovalidate>Verbindung testen</button>'
        . '</section>';

    $html .= '<section class="block"><h2>Bestätigung & Benachrichtigung</h2>'
        . '<div class="field"><label for="confirmation">Zusatztext für Bestätigungsseite und -mail (optional)</label><textarea id="confirmation" name="type[confirmation]" rows="3" placeholder="z. B. Bitte halten Sie Ihren Mietvertrag bereit.">' . e($type['confirmation']) . '</textarea></div>'
        . '<div class="field"><label for="notification">Weitere Empfänger für Buchungen und Absagen (optional, E-Mail, mehrere mit Komma)</label><input id="notification" name="type[notification]" value="' . e($type['notification']) . '">'
        . '<p class="help">Sie selbst erhalten jede Buchung und Absage ohnehin an Ihre E-Mail-Adresse <strong>' . e($me['email'] !== '' ? $me['email'] : '(noch keine hinterlegt)') . '</strong>. Hier tragen Sie zusätzliche Empfänger ein, z. B. ein Sekretariat.</p></div>'
        . '</section>';

    $html .= '<div class="toolbar"><button type="submit" name="save" value="1" class="btn primary">Speichern</button>';
    if ($id) {
        $html .= '<button type="submit" name="duplicate" value="1" class="btn" formnovalidate>Duplizieren</button>'
            . '<button type="submit" name="delete" value="1" class="btn danger" formnovalidate data-confirm="Aktion wirklich löschen?">Löschen</button>';
    }
    $html .= '</div></form>';

    // Vorschau
    if ($id && !$errors && !isset($GLOBALS['form'])) {
        $html .= '<section class="block preview"><h2>Vorschau freie Termine</h2>';
        try {
            $free = Booking::freeSlots($type);
            if (!$free) {
                $html .= '<p>Aktuell sind keine Termine frei (Zeitfenster vorbei, ausgebucht oder Kalender belegt).</p>';
            } else {
                $days = [];
                foreach ($free as $slotList) {
                    $days[local($slotList['start'])->format('Y-m-d')][] = $slotList;
                }
                $html .= '<p>' . count($free) . ' freie Termine an ' . count($days) . ' Tag(en):</p><ul class="day-list">';
                foreach ($days as $list) {
                    $html .= '<li><strong>' . e(date_short($list[0]['start'])) . '</strong> ' . count($list) . ' frei · '
                        . e(timeOfDay($list[0]['start'])) . '–' . e(timeOfDay(end($list)['start'])) . ' Uhr</li>';
                }
                $html .= '</ul>';
            }
        } catch (Throwable $e) {
            $html .= '<div class="alert error">Kalender nicht erreichbar: ' . e($e->getMessage()) . '</div>';
        }
        $html .= '</section>';
    }
    admin_page($title, $html, 'event_types');
    exit;
}

if ($s === 'bookings') {
    $eventTypeId = (int) ($_GET['event_type'] ?? 0);
    $filter = (string) ($_GET['filter'] ?? 'upcoming');
    $eventTypes = Db::all('SELECT id, title FROM event_types WHERE user_id = ? ORDER BY created DESC, id DESC', [ME]);
    $conditions = ['a.user_id = ?'];
    $p = [ME];
    if ($eventTypeId) {
        $conditions[] = 'b.event_type_id = ?';
        $p[] = $eventTypeId;
    }
    $now = time();
    $sortOrder = 'b.start ASC';
    switch ($filter) {
        case 'past':
            $conditions[] = "b.status = 'confirmed' AND b.end <= ?";
            $p[] = $now;
            $sortOrder = 'b.start DESC';
            break;
        case 'cancelled':
            $conditions[] = "b.status = 'cancelled'";
            $sortOrder = 'b.cancelled DESC';
            break;
        case 'all':
            break;
        default:
            $filter = 'upcoming';
            $conditions[] = "b.status = 'confirmed' AND b.end > ?";
            $p[] = $now;
    }
    $sql = 'SELECT b.*, a.title, a.slug, a.cancel_hours FROM bookings b JOIN event_types a ON a.id = b.event_type_id'
        . ($conditions ? ' WHERE ' . implode(' AND ', $conditions) : '') . " ORDER BY $sortOrder LIMIT 1000";
    $list = Db::all($sql, $p);

    $isEvent = $eventTypeId && Db::value("SELECT 1 FROM event_types WHERE id = ? AND user_id = ? AND kind = 'event'", [$eventTypeId, ME]);
    $html = '<div class="title-row"><h1>Buchungen</h1><div class="btn-group">'
        . ($isEvent ? '<a class="btn" href="?s=guest_list&amp;event_type=' . $eventTypeId . '" target="_blank" rel="noopener">Gästeliste drucken ↗</a>' : '')
        . '<a class="btn" href="?s=export&amp;event_type=' . $eventTypeId . '">CSV-Export</a></div></div>'
        . '<form method="get" class="filter"><input type="hidden" name="s" value="bookings">'
        . '<select name="event_type" aria-label="Aktion"><option value="0">Alle Aktionen</option>';
    foreach ($eventTypes as $typeRow) {
        $html .= '<option value="' . $typeRow['id'] . '"' . ($typeRow['id'] == $eventTypeId ? ' selected' : '') . '>' . e($typeRow['title']) . '</option>';
    }
    $html .= '</select><select name="filter" aria-label="Zeitraum">';
    foreach (['upcoming' => 'Kommende', 'past' => 'Vergangene', 'cancelled' => 'Abgesagte', 'all' => 'Alle'] as $k => $l) {
        $html .= '<option value="' . $k . '"' . ($k === $filter ? ' selected' : '') . '>' . $l . '</option>';
    }
    $html .= '</select><button class="btn small" type="submit">Anzeigen</button></form>';

    if (!$list) {
        $html .= '<p class="empty">Keine Buchungen gefunden.</p>';
    } else {
        $persons = array_sum(array_map(fn ($b) => $b['status'] === 'confirmed' ? (int) $b['persons'] : 0, $list));
        $html .= '<p class="muted">' . count($list) . ' Buchung(en)' . ($persons !== count($list) ? ', ' . $persons . ' Personen bestätigt' : '') . '</p><div class="table-scroll"><table class="list bookings"><thead><tr>'
            . '<th>Termin</th><th>Name / Angaben</th>' . ($eventTypeId ? '' : '<th>Aktion</th>') . '<th>Kalender</th><th></th></tr></thead><tbody>';
        $lastDay = '';
        foreach ($list as $b) {
            $day = date_long((int) $b['start']);
            if ($day !== $lastDay && $filter !== 'cancelled') {
                $html .= '<tr class="day-row"><th colspan="' . ($eventTypeId ? 4 : 5) . '">' . e($day) . '</th></tr>';
                $lastDay = $day;
            }
            $calStatus = (string) $b['calendar_status'];
            $calClass = $calStatus === 'ok' ? 'badge-green' : (str_starts_with($calStatus, 'error') || str_starts_with($calStatus, 'remove_error') ? 'badge-red' : 'badge-grey');
            $answers = '';
            foreach (Booking::answers($b) as [$label, $value]) {
                $answers .= '<dt>' . e($label) . '</dt><dd>' . nl2br(e($value !== '' ? $value : '–')) . '</dd>';
            }
            $pay = Payments::forBooking((int) $b['id']);
            $paymentInfo = $paymentBadge = '';
            if ($pay) {
                [$payText, $payClass, $payDetails] = Payments::label($pay);
                $paymentBadge = ' <span class="' . $payClass . '">' . e($payText) . '</span>';
                $paymentInfo = '<dt>Zahlung</dt><dd>' . e($payText) . ($payDetails !== '' ? '<br>' . e($payDetails) : '') . '</dd>'
                    . '<dt>Rechnungsanschrift</dt><dd>' . nl2br(e(implode("\n", array_filter([$pay['company'], $pay['street'], trim($pay['postal_code'] . ' ' . $pay['city']),
                        Sevdesk::isGermany($pay['country']) ? '' : $pay['country'], $pay['vat_id'] !== '' ? 'USt-IdNr. ' . $pay['vat_id'] : ''])))) . '</dd>';
            }
            $statusBadge = ['confirmed' => '', 'pending_payment' => '<br><span class="badge-grey">reserviert</span>', 'expired' => '<br><span class="badge-grey">nicht bezahlt</span>'][$b['status']] ?? '<br><span class="badge-red">abgesagt</span>';
            $html .= '<tr' . ($b['status'] !== 'confirmed' ? ' class="cancelled"' : '') . '>'
                . '<td class="time">' . ($filter === 'cancelled' ? e(date_short((int) $b['start'])) . '<br>' : '') . e(timeOfDay((int) $b['start'])) . '–' . e(timeOfDay((int) $b['end']))
                . $statusBadge . '</td>'
                . '<td><details><summary><strong>' . e($b['name']) . '</strong>' . ((int) $b['persons'] > 1 ? ' <span class="badge-grey">' . (int) $b['persons'] . ' Personen</span>' : '') . $paymentBadge
                . ' · <a href="mailto:' . e($b['email']) . '">' . e($b['email']) . '</a></summary>'
                . '<dl class="answers">' . $answers . $paymentInfo . '<dt>Gebucht am</dt><dd>' . date('d.m.Y H:i', (int) $b['created']) . '</dd>'
                . ($b['cancelled'] ? '<dt>Abgesagt am</dt><dd>' . date('d.m.Y H:i', (int) $b['cancelled']) . '</dd>' : '') . '</dl></details></td>'
                . ($eventTypeId ? '' : '<td>' . e($b['title']) . '</td>')
                . '<td><span class="' . $calClass . '" title="' . e($calStatus) . '">' . e(Booking::calendarStatusText($calStatus)) . '</span></td><td class="actions-cell">';
            if ($pay && $pay['job_error'] !== '' && in_array($pay['status'], ['paid', 'refunded'], true)) {
                $html .= '<form method="post" action="?s=bookings">' . csrf_field() . '<input type="hidden" name="back_event_type" value="' . $eventTypeId . '"><input type="hidden" name="back_filter" value="' . e($filter) . '">'
                    . '<input type="hidden" name="booking" value="' . $b['id'] . '"><button class="btn small" name="retry_invoice" value="1">Rechnung erneut versuchen</button></form>';
            }
            if ($b['status'] === 'confirmed') {
                $back = '<input type="hidden" name="back_event_type" value="' . $eventTypeId . '"><input type="hidden" name="back_filter" value="' . e($filter) . '">';
                if (str_starts_with($calStatus, 'error') || str_starts_with($calStatus, 'remove_error') || $calStatus === '') {
                    $html .= '<form method="post" action="?s=bookings">' . csrf_field() . $back . '<input type="hidden" name="booking" value="' . $b['id'] . '">'
                        . '<button class="btn small" name="transfer" value="1">Erneut eintragen</button></form>';
                }
                if ((int) $b['end'] > $now) {
                    $html .= '<details class="cancel-menu"><summary class="btn small">Absagen</summary><form method="post" action="?s=bookings">' . csrf_field() . $back
                        . '<input type="hidden" name="booking" value="' . $b['id'] . '">'
                        . '<label><input type="checkbox" name="notify" value="1" checked> Kunde per E-Mail informieren</label>'
                        . ($pay && $pay['status'] === 'paid' ? '<label><input type="checkbox" name="refund" value="1" checked> ' . e(Event::priceText((int) $pay['amount_cents'])) . ' über Stripe erstatten'
                            . (Payments::invoicesActive() ? ' (mit Gutschrift aus sevDesk)' : '') . '</label>' : '')
                        . '<button class="btn small danger" name="cancel" value="1">Termin absagen</button></form></details>';
                }
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    }
    admin_page('Buchungen', $html, 'bookings');
    exit;
}

// Standard: Aktionsübersicht
$eventTypes = Db::all('SELECT a.*,
        (SELECT COUNT(*) FROM bookings b WHERE b.event_type_id = a.id AND b.status = \'confirmed\' AND b.end > ?) AS upcoming,
        (SELECT COUNT(*) FROM bookings b WHERE b.event_type_id = a.id AND b.status = \'confirmed\') AS total,
        (SELECT COALESCE(SUM(b.persons), 0) FROM bookings b WHERE b.event_type_id = a.id AND b.status = \'confirmed\') AS persons,
        e.status AS ev_status, e.start AS ev_start, e.end AS ev_end, e.capacity AS ev_capacity
    FROM event_types a LEFT JOIN events e ON e.event_type_id = a.id
    WHERE a.user_id = ? ORDER BY a.active DESC, a.created DESC, a.id DESC', [time(), ME]);
$html = '<div class="title-row"><h1>Aktionen</h1><div class="btn-group"><a class="btn" href="?s=event">+ Neue Veranstaltung</a>'
    . '<a class="btn primary" href="?s=event_type">+ Neue Aktion</a></div></div>';
if (!$eventTypes) {
    $html .= '<div class="empty-block"><p>Noch keine Aktion angelegt.</p><p>Eine Aktion ist eine Buchungsseite mit eigenem Link, z. B. „Mietergespräche Rodauer Weg 29, 17.–19. Januar“.</p>'
        . '<a class="btn primary" href="?s=event_type">Erste Aktion anlegen</a></div>';
} else {
    $html .= '<div class="table-scroll"><table class="list"><thead><tr><th>Aktion</th><th>Zeitraum</th><th>Buchungen</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($eventTypes as $type) {
        if ($type['kind'] === 'event') {
            $html .= event_row($type);
            continue;
        }
        $html .= '<tr><td><a href="?s=event_type&amp;id=' . $type['id'] . '"><strong>' . e($type['title']) . '</strong></a><br>'
            . '<a class="link-small" href="' . e(event_type_url($type)) . '" target="_blank" rel="noopener">' . e(event_type_url($type)) . '</a></td>'
            . '<td>' . period_text((int) $type['id']) . '</td>'
            . '<td><a href="?s=bookings&amp;event_type=' . $type['id'] . '">' . (int) $type['upcoming'] . ' kommend</a><br><span class="muted">' . (int) $type['total'] . ' insgesamt</span></td>'
            . '<td>' . ((int) $type['active'] ? '<span class="badge-green">aktiv</span>' : '<span class="badge-grey">inaktiv</span>') . '</td>'
            . '<td class="actions-cell"><a class="btn small" href="?s=event_type&amp;id=' . $type['id'] . '">Bearbeiten</a></td></tr>';
    }
    $html .= '</tbody></table></div>';
}
admin_page('Aktionen', $html, 'event_types');
