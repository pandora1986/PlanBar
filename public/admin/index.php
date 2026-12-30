<?php
declare(strict_types=1);

/*
 * Nutzerverwaltung: Mitarbeiterkonten, Design-Vorlagen der Buchungsseiten und globale Einstellungen (Firmenname, Logo, Texte, Mailversand).
 * Keine Terminplaner-Funktionen – die liegen unter /planer/.
 * Anmeldung mit Benutzer/Passwort-Hash aus config.php → admin.
 */

const PB_AREA = 'admin';
require __DIR__ . '/../../src/bootstrap.php';
security_header(true);
Auth::session('admin');

$s = (string) ($_GET['s'] ?? 'users');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post) {
    check_csrf();
}

// ---------------------------------------------------------------- Anmeldung
if (!Auth::loggedIn()) {
    $cfg = config()['admin'];
    if ((string) $cfg['password_hash'] === '') {
        admin_page('Einrichtung', '<div class="narrow"><h1>Noch kein Admin-Passwort</h1>'
            . '<p>In der Datei <code>config.php</code> ist noch kein Passwort hinterlegt. Einen Hash erzeugen Sie mit</p>'
            . '<pre>php bin/admin-hash.php</pre><p>und tragen ihn unter <code>admin → password_hash</code> ein.</p></div>');
        exit;
    }
    $errors = '';
    if ($post && $s === 'login') {
        if (($locked = Auth::locked()) !== null) {
            $errors = $locked;
        } elseif (hash_equals((string) $cfg['user'], (string) ($_POST['user'] ?? ''))
            && password_verify((string) ($_POST['password'] ?? ''), (string) $cfg['password_hash'])) {
            Auth::login(['display_name' => 'Administrator']);
            reset_throttle('login');
            redirect('./');
        } else {
            $errors = Auth::failedAttempt();
        }
    }
    admin_page('Anmelden', Auth::form('Nutzerverwaltung', $errors));
    exit;
}
if ($s === 'logout' && $post) {
    Auth::logout();
}

function planner_url(): string
{
    return base_url() . '/planer/';
}

// ---------------------------------------------------------------- Mitarbeiter: speichern, Passwort, löschen
if ($s === 'users' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    $member = $id ? User::find($id) : null;
    if ($id && !$member) {
        message('error', 'Mitarbeiter nicht gefunden.');
        redirect('?s=users');
    }

    // Aktionen ohne Mitarbeiter zuordnen
    if (isset($_POST['assign'])) {
        $target = User::find((int) ($_POST['target'] ?? 0));
        if ($target) {
            $count = Db::execute('UPDATE event_types SET user_id = ? WHERE user_id IS NULL OR user_id NOT IN (SELECT id FROM users)', [(int) $target['id']]);
            message('ok', "$count Aktion(en) an {$target['name']} übertragen.");
        }
        redirect('?s=users');
    }

    if ($member && isset($_POST['reset_password'])) {
        $pw = User::randomPassword();
        Db::update('users', $id, ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'must_change_password' => 1]);
        $_SESSION['new_password'] = [$member['username'], $pw];
        redirect('?s=users&id=' . $id);
    }

    if ($member && isset($_POST['remove_caldav'])) {
        Db::update('users', $id, ['caldav_user' => '', 'caldav_password' => '']);
        message('ok', 'Kalender-Zugang von ' . $member['name'] . ' entfernt.');
        redirect('?s=users&id=' . $id);
    }

    if ($member && isset($_POST['delete'])) {
        $count = (int) Db::value('SELECT COUNT(*) FROM event_types WHERE user_id = ?', [$id]);
        $target = User::find((int) ($_POST['transfer_to'] ?? 0));
        if ($count > 0 && (!$target || (int) $target['id'] === $id)) {
            message('error', "{$member['name']} hat $count Aktion(en). Bitte wählen Sie, wer sie übernimmt.");
            redirect('?s=users&id=' . $id);
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        if ($count > 0) {
            Db::execute('UPDATE event_types SET user_id = ? WHERE user_id = ?', [(int) $target['id'], $id]);
        }
        Db::execute('DELETE FROM users WHERE id = ?', [$id]);
        $pdo->commit();
        message('ok', 'Mitarbeiter ' . $member['name'] . ' gelöscht' . ($count > 0 ? ", $count Aktion(en) an {$target['name']} übertragen." : '.'));
        redirect('?s=users');
    }

    // Speichern (neu oder bearbeiten)
    // Anmeldename ist die E-Mail-Adresse (Spalte benutzername, klein geschrieben)
    $email = User::loginName((string) ($_POST['email'] ?? ''));
    $input = [
        'username' => $email,
        'name' => trim((string) ($_POST['name'] ?? '')),
        'email' => $email,
        // Neue Konten sind aktiv; die Checkbox „Konto aktiv“ gibt es nur beim Bearbeiten
        'active' => !$member || !empty($_POST['active']) ? 1 : 0,
    ];
    $pw = (string) ($_POST['password'] ?? '');
    $errors = [];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 200) {
        $errors[] = 'Bitte eine gültige E-Mail-Adresse angeben. Sie ist zugleich der Anmeldename.';
    } elseif (Db::value('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$email, $id])) {
        $errors[] = 'Die E-Mail-Adresse „' . $email . '“ gehört bereits zu einem anderen Mitarbeiter.';
    }
    if ($input['name'] === '') {
        $errors[] = 'Bitte einen Namen angeben.';
    }
    if (!$member && $pw !== '' && ($f = User::passwordErrors($pw)) !== null) {
        $errors[] = $f;
    }
    if ($errors) {
        $GLOBALS['form'] = [$input + ['id' => $id], $errors];
    } else {
        if ($member) {
            Db::update('users', $id, $input);
            message('ok', 'Gespeichert.');
        } else {
            $generated = $pw === '';
            $pw = $generated ? User::randomPassword() : $pw;
            $id = Db::insert('users', $input + [
                'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'must_change_password' => 1,
                'created' => time(),
            ]);
            $_SESSION['new_password'] = [$input['username'], $generated ? $pw : null];
        }
        redirect('?s=users&id=' . $id);
    }
}

// ---------------------------------------------------------------- Vorlagen (Design der Buchungsseiten)
if ($s === 'template' && $post) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && !Templates::find($id)) {
        redirect('?s=templates');
    }
    if (isset($_POST['delete']) && $id > 0) {
        $n = Db::execute('UPDATE event_types SET template_id = NULL WHERE template_id = ?', [$id]);
        Db::execute('DELETE FROM templates WHERE id = ?', [$id]);
        message('ok', 'Vorlage gelöscht.' . ($n ? " $n Aktion(en) nutzen jetzt wieder das Standard-Aussehen." : ''));
        redirect('?s=templates');
    }
    if (isset($_POST['duplicate']) && $id > 0) {
        $v = Templates::find($id);
        $v['name'] = mb_substr($v['name'] . ' (Kopie)', 0, 80);
        $new = Db::insert('templates', Templates::toRow($v) + ['created' => time()]);
        message('ok', 'Vorlage kopiert.');
        redirect('?s=template&id=' . $new);
    }
    [$v, $errors] = Templates::normalize((array) ($_POST['template'] ?? []));
    if ($errors) {
        $GLOBALS['template_form'] = [$v, $errors];
        $_GET['id'] = (string) $id;
        $s = 'template';
    } else {
        if ($id > 0) {
            Db::update('templates', $id, Templates::toRow($v));
        } else {
            $id = Db::insert('templates', Templates::toRow($v) + ['created' => time()]);
        }
        message('ok', 'Vorlage gespeichert.');
        redirect(isset($_POST['preview']) ? '?s=preview&id=' . $id : '?s=template&id=' . $id);
    }
}

if ($s === 'preview') {
    $v = Templates::find((int) ($_GET['id'] ?? 0));
    if (!$v) {
        redirect('?s=templates');
    }
    // Beispieltermine an den nächsten Werktagen, jeweils vormittags und nachmittags
    $free = [];
    for ($day = strtotime('tomorrow'), $n = 0; $n < 6; $day += 86400) {
        if ((int) local($day)->format('N') >= 6) {
            continue;
        }
        foreach ([9 * 60, 9 * 60 + 45, 10 * 60 + 30, 14 * 60, 14 * 60 + 45, 16 * 60] as $min) {
            $free[] = ['start' => local($day)->setTime(0, 0)->getTimestamp() + $min * 60, 'free' => 1];
        }
        $n++;
    }
    $content = '<h1>Beratungsgespräch vereinbaren</h1>'
        . '<div class="intro"><p>So sieht eine Buchungsseite mit dieser Vorlage aus. Wählen Sie einen passenden Termin – die Bestätigung kommt per E-Mail.</p></div>'
        . '<p class="info">Dauer: 45 Minuten · Ort: Musterstraße 1, 80331 München</p>'
        . slot_picker_html($free, $free[1]['start'])
        . '<div class="field" style="margin-top:1.5rem"><label for="tpl-name-new">Vor- und Nachname <span class="required">*</span></label><input id="tpl-name-new" value="Erika Mustermann"></div>'
        . '<div class="alert ok">Beispiel für eine Erfolgsmeldung.</div>'
        . '<div class="actions"><button type="button" class="btn">Zurück</button><button type="button" class="btn primary">Weiter</button></div>';
    $banner = '<div style="background:#1d2430;color:#fff;font:14px/1.4 system-ui,sans-serif;padding:8px 16px;text-align:center">'
        . 'Vorschau der Vorlage <strong>' . e($v['name']) . '</strong> · <a style="color:#fff" href="?s=template&amp;id=' . $v['id'] . '">zurück zur Bearbeitung</a></div>';
    page('Vorschau: ' . $v['name'], $content, [
        'template' => $v,
        'preamble' => $banner,
        'steps' => ['appointment' => 'Termin', 'data' => 'Ihre Daten', 'review' => 'Prüfen', 'done' => 'Bestätigung'],
        'active' => 'appointment',
        'script' => 'booking.js',
    ]);
    exit;
}

if ($s === 'template') {
    $id = (int) ($_GET['id'] ?? 0);
    [$v, $errors] = $GLOBALS['template_form'] ?? [null, []];
    if (!$v) {
        $v = $id ? Templates::find($id) : Templates::DEFAULTS;
        if (!$v) {
            redirect('?s=templates');
        }
    }
    $title = $id ? 'Vorlage bearbeiten' : 'Neue Vorlage';
    $html = '<p><a href="?s=templates">← Alle Vorlagen</a></p><div class="title-row"><h1>' . e($title) . '</h1>'
        . ($id ? '<a class="btn" href="?s=preview&amp;id=' . $id . '" target="_blank" rel="noopener">Vorschau öffnen ↗</a>' : '') . '</div>';
    if ($errors) {
        $html .= '<div class="alert error" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $errors)) . '</ul></div>';
    }
    $color = fn (string $k, string $label, string $help) => '<div class="field"><label for="tpl-' . $k . '">' . e($label) . '</label>'
        . '<input type="color" id="tpl-' . $k . '" name="template[' . $k . ']" value="' . e($v[$k]) . '">'
        . ($help !== '' ? '<p class="help">' . e($help) . '</p>' : '') . '</div>';
    $select = function (string $k, string $label, array $options) use ($v) {
        $h = '<div class="field"><label for="tpl-' . $k . '">' . e($label) . '</label><select id="tpl-' . $k . '" name="template[' . $k . ']">';
        foreach ($options as $value => $text) {
            $h .= '<option value="' . e((string) $value) . '"' . ((string) $v[$k] === (string) $value ? ' selected' : '') . '>' . e($text) . '</option>';
        }
        return $h . '</select></div>';
    };

    $html .= '<form method="post" action="?s=template" class="block">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<h2>Allgemein</h2><div class="grid2">'
        . '<div class="field"><label for="tpl-name">Name</label><input id="tpl-name" name="template[name]" value="' . e($v['name']) . '" required maxlength="80" placeholder="z. B. Hausfarben Firma Muster"><p class="help">So erscheint die Vorlage in der Auswahl im Terminplaner.</p></div>'
        . '<div class="field"><label for="tpl-description">Kurzbeschreibung (optional)</label><input id="tpl-description" name="template[description]" value="' . e($v['description']) . '" maxlength="300"><p class="help">Hinweis für die Mitarbeiter, wofür die Vorlage gedacht ist.</p></div>'
        . '<div class="field"><label for="tpl-company">Name im Kopf (optional)</label><input id="tpl-company" name="template[company]" value="' . e($v['company']) . '" maxlength="120"><p class="help">Leer = Firmenname aus den Einstellungen.</p></div>'
        . '<div class="field"><label for="tpl-logo_url">Logo-Adresse (optional)</label><input type="url" id="tpl-logo_url" name="template[logo_url]" value="' . e($v['logo_url']) . '" placeholder="https://…/logo.png"><p class="help">Leer = Logo aus den Einstellungen.</p></div>'
        . '</div><h2>Farben</h2><div class="grid3">';
    foreach (Templates::COLORS as $k => [$label, $help]) {
        $html .= $color($k, $label, $help);
    }
    $html .= '</div><h2>Kopfbereich</h2><div class="grid3">'
        . $select('header_style', 'Stil', Templates::HEADER_STYLES)
        . $color('header_background', 'Balkenfarbe', 'Nur beim farbigen Balken.')
        . $color('header_text', 'Schriftfarbe im Balken', 'Für den Firmennamen, falls kein Logo gesetzt ist.')
        . '</div><h2>Schrift und Formen</h2><div class="grid3">'
        . $select('font', 'Schrift', array_map(fn ($s) => $s[0], Templates::FONTS))
        . '<div class="field"><label for="tpl-radius">Eckenrundung</label><input type="number" id="tpl-radius" name="template[radius]" value="' . (int) $v['radius'] . '" min="0" max="24"><p class="help">0 = eckig, 24 = sehr rund (Pixel).</p></div>'
        . '<div class="field"><span class="label">Details</span>'
        . '<label class="toggle"><input type="checkbox" name="template[button_uppercase]" value="1"' . ($v['button_uppercase'] ? ' checked' : '') . '> Knöpfe in Großbuchstaben</label>'
        . '<label class="toggle"><input type="checkbox" name="template[decor_bar]" value="1"' . ($v['decor_bar'] ? ' checked' : '') . '> Zierleiste unter der Überschrift (Haupt- und Zweitfarbe)</label></div>'
        . '</div>'
        . '<details class="field"' . ($v['css'] !== '' ? ' open' : '') . '><summary>Eigenes CSS (für Fortgeschrittene)</summary>'
        . '<textarea name="template[css]" rows="5" spellcheck="false" aria-label="Eigenes CSS" style="font-family:ui-monospace,monospace;font-size:.85rem">' . e($v['css']) . '</textarea>'
        . '<p class="help">Wird nach allen anderen Regeln eingefügt, z. B. <code>.card{box-shadow:none}</code>.</p></details>'
        . '<div class="toolbar"><button class="btn primary" type="submit" name="save" value="1">Speichern</button>'
        . '<button class="btn" type="submit" name="preview" value="1">Speichern und Vorschau</button>';
    if ($id) {
        $html .= '<button class="btn" type="submit" name="duplicate" value="1" formnovalidate>Duplizieren</button>';
    }
    $html .= '</div></form>';

    if ($id) {
        $user = Db::all('SELECT a.title, a.slug, n.name FROM event_types a LEFT JOIN users n ON n.id = a.user_id WHERE a.template_id = ? ORDER BY a.title', [$id]);
        $html .= '<section class="block"><h2>Verwendet von</h2>';
        if ($user) {
            $html .= '<ul class="event-type-list">';
            foreach ($user as $a) {
                $html .= '<li><strong>' . e($a['title']) . '</strong>' . ($a['name'] ? ' · ' . e($a['name']) : '') . ' · <a href="' . e(event_type_url($a)) . '" target="_blank" rel="noopener">Buchungsseite</a></li>';
            }
            $html .= '</ul>';
        } else {
            $html .= '<p class="muted">Noch keine Aktion nutzt diese Vorlage. Mitarbeiter wählen sie im Terminplaner unter „Design der Buchungsseite“.</p>';
        }
        $html .= '</section><form method="post" action="?s=template" class="block danger-zone">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<h2>Vorlage löschen</h2><p>Aktionen mit dieser Vorlage erhalten wieder das Standard-Aussehen.</p>'
            . '<button class="btn danger" name="delete" value="1" data-confirm="Vorlage „' . e($v['name']) . '“ wirklich löschen?">Vorlage löschen</button></form>';
    }
    admin_page($title, $html, 'templates');
    exit;
}

if ($s === 'templates') {
    $templates = Templates::all();
    $usage = Templates::usage();
    $html = '<div class="title-row"><h1>Vorlagen</h1><a class="btn primary" href="?s=template">+ Neue Vorlage</a></div>'
        . '<p class="help">Vorlagen bestimmen das Aussehen der Buchungsseiten: Farben, Schrift, Kopfbereich und Logo. Mitarbeiter wählen im Terminplaner je Aktion eine Vorlage. Aktionen ohne Vorlage nutzen Farbe und Logo aus den <a href="?s=settings">Einstellungen</a>.</p>';
    if (!$templates) {
        $html .= '<div class="empty-block"><p>Noch keine Vorlagen angelegt.</p><a class="btn primary" href="?s=template">Erste Vorlage anlegen</a></div>';
    } else {
        $html .= '<div class="template-list">';
        foreach ($templates as $v) {
            $n = $usage[$v['id']] ?? 0;
            $html .= '<article class="template-card">'
                . '<div class="template-swatch" aria-hidden="true" style="background:' . e($v['background']) . '">'
                . '<span style="background:' . e($v['header_style'] === 'bar' ? $v['header_background'] : $v['background']) . '"></span>'
                . '<i style="background:' . e($v['accent']) . '"></i><i style="background:' . e($v['accent2']) . '"></i><i style="background:' . e($v['heading']) . '"></i></div>'
                . '<div class="template-text"><h2><a href="?s=template&amp;id=' . $v['id'] . '">' . e($v['name']) . '</a></h2>'
                . ($v['description'] !== '' ? '<p class="muted">' . e($v['description']) . '</p>' : '')
                . '<p class="help">' . ($n ? $n . ' Aktion(en)' : 'noch nicht verwendet') . '</p>'
                . '<div class="btn-group"><a class="btn small" href="?s=template&amp;id=' . $v['id'] . '">Bearbeiten</a>'
                . '<a class="btn small" href="?s=preview&amp;id=' . $v['id'] . '" target="_blank" rel="noopener">Vorschau ↗</a></div></div></article>';
        }
        $html .= '</div>';
    }
    admin_page('Vorlagen', $html, 'templates');
    exit;
}

// ---------------------------------------------------------------- Einstellungen speichern
const SETTINGS = [
    'company' => ['Firmenname', 'Erscheint im Kopf der Buchungsseite und als Absendername der E-Mails.'],
    'logo_url' => ['Logo-Adresse (optional)', 'Vollständige https-Adresse eines Logos. Ersetzt den Firmennamen im Kopf.'],
    'color' => ['Akzentfarbe', 'Farbe für Knöpfe und Hervorhebungen.'],
    'contact_note' => ['Kontakthinweis', 'z. B. „Telefonische Terminvereinbarung: 0171 … (Mo–Do 9–17 Uhr)“. Steht in E-Mails und erscheint, wenn keine Termine frei sind.'],
    'footer' => ['Fußzeile', 'Freitext unter jeder Buchungsseite.'],
    'imprint_url' => ['Impressum-Adresse', ''],
    'privacy_url' => ['Datenschutz-Adresse', 'Wenn gesetzt, muss vor der Buchung den Datenschutzhinweisen zugestimmt werden.'],
];

if ($s === 'settings' && $post && isset($_POST['payments'])) {
    require __DIR__ . '/../../src/admin_payments.php';
    admin_payments_save();
    redirect('?s=settings#zahlung');
}

if ($s === 'settings' && $post) {
    if (isset($_POST['test_mail'])) {
        $to = trim((string) ($_POST['test_mail_to'] ?? ''));
        try {
            Mailer::send($to, 'Testmail von PlanBar', "Diese Testmail wurde aus der Nutzerverwaltung von PlanBar versendet.\n\n" . date('d.m.Y H:i:s'));
            message('ok', !empty(config()['mail']['test_mode']) ? 'Testmodus: Mail wurde nur im Mail-Protokoll abgelegt.' : "Testmail an $to versendet.");
        } catch (Throwable $e) {
            message('error', 'Versand fehlgeschlagen: ' . $e->getMessage());
        }
    } else {
        $input = (array) ($_POST['settings'] ?? []);
        foreach (array_keys(SETTINGS) as $k) {
            $value = trim(str_replace("\r\n", "\n", (string) ($input[$k] ?? '')));
            if (in_array($k, ['logo_url', 'imprint_url', 'privacy_url'], true) && $value !== '' && !preg_match('~^https?://\S+$~', $value)) {
                message('error', SETTINGS[$k][0] . ': bitte eine vollständige Adresse mit https:// angeben.');
                continue;
            }
            if ($k === 'color' && !preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
                $value = '#1f6f8b';
            }
            set_setting($k, $value);
        }
        set_setting('overview', !empty($input['overview']) ? '1' : '0');
        [$embed, $invalid] = parse_embed_origins((string) ($input['embed_allowed'] ?? ''));
        if ($invalid) {
            message('error', 'Einbetten erlaubt für: nicht übernommen: ' . implode(', ', $invalid) . ' – erwartet wird eine Adresse wie https://cloud.example.de');
        }
        set_setting('embed_allowed', implode("\n", $embed));
        message('ok', 'Einstellungen gespeichert.');
    }
    redirect('?s=settings');
}

// ---------------------------------------------------------------- Mail-Protokoll anzeigen
if ($s === 'mail') {
    $file = basename((string) ($_GET['file'] ?? ''));
    $path = config()['data_dir'] . '/mails/' . $file;
    if (!preg_match('/^[\w-]+\.eml$/', $file) || !is_file($path)) {
        http_response_code(404);
        admin_page('Nicht gefunden', '<p>Mail nicht gefunden.</p>', 'settings');
        exit;
    }
    $raw = (string) file_get_contents($path);
    [$header, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    // Textteil lesbar machen
    $text = $body;
    if (preg_match('/Content-Transfer-Encoding: quoted-printable\r\n\r\n(.*?)(?:\r\n--(?:pb|tb)-|$)/s', $raw, $m)) {
        $text = quoted_printable_decode($m[1]);
    }
    $headers = iconv_mime_decode_headers($header, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    $headerText = $headers
        ? implode("\n", array_map(fn ($k, $v) => "$k: " . (is_array($v) ? implode(', ', $v) : $v), array_keys($headers), $headers))
        : $header;
    $attachment = preg_match('/filename="([^"]+)"/', $body, $to) ? '<p class="muted">Anhang: ' . e($to[1]) . '</p>' : '';
    admin_page('Mail', '<p><a href="?s=settings#mails">← Zurück</a></p><h1>Mail aus dem Testmodus</h1>'
        . '<pre class="mail-header">' . e($headerText) . '</pre><pre class="mail-text">' . e($text) . '</pre>' . $attachment, 'settings');
    exit;
}
// ================================================================ Seiten

if ($s === 'users' && (isset($_GET['id']) || isset($GLOBALS['form']) || isset($_GET['new']))) {
    if (isset($GLOBALS['form'])) {
        [$member, $errors] = $GLOBALS['form'];
    } else {
        $id = (int) ($_GET['id'] ?? 0);
        $member = $id ? User::find($id) : ['id' => 0, 'username' => '', 'name' => '', 'email' => '', 'active' => 1];
        if (!$member) {
            http_response_code(404);
            admin_page('Nicht gefunden', '<p>Mitarbeiter nicht gefunden.</p>', 'users');
            exit;
        }
        $errors = [];
    }
    $id = (int) $member['id'];
    $title = $id ? $member['name'] : 'Neuer Mitarbeiter';
    $html = '<p><a href="?s=users">← Alle Mitarbeiter</a></p><h1>' . e($title) . '</h1>';

    if (!empty($_SESSION['new_password'])) {
        [$bn, $pw] = $_SESSION['new_password'];
        unset($_SESSION['new_password']);
        $html .= '<div class="alert ok credentials"><strong>Zugangsdaten zum Weitergeben</strong>'
            . '<dl><dt>Adresse</dt><dd>' . e(planner_url()) . '</dd><dt>Anmeldename (E-Mail)</dt><dd><code>' . e($bn) . '</code></dd>'
            . '<dt>Vorläufiges Passwort</dt><dd>' . ($pw !== null ? '<code>' . e($pw) . '</code>' : '(wie eingegeben)') . '</dd></dl>'
            . '<p class="help">Das Passwort wird nur jetzt angezeigt. Beim ersten Anmelden muss der Mitarbeiter ein eigenes Passwort festlegen.</p></div>';
    }
    if ($errors) {
        $html .= '<div class="alert error" role="alert"><strong>Bitte korrigieren:</strong><ul>' . implode('', array_map(fn ($f) => '<li>' . e($f) . '</li>', $errors)) . '</ul></div>';
    }

    $html .= '<form method="post" action="?s=users" class="block">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<h2>Konto</h2><div class="grid2">'
        . '<div class="field"><label for="name">Name</label><input id="name" name="name" value="' . e($member['name']) . '" required maxlength="120" placeholder="z. B. Anna Berger"></div>'
        . '<div class="field"><label for="email">E-Mail-Adresse</label><input type="email" id="email" name="email" value="' . e($member['email']) . '" required maxlength="200" placeholder="z. B. anna.berger@example.de" autocomplete="off">'
        . '<p class="help">Damit meldet sich der Mitarbeiter im Terminplaner an. Wird außerdem als Empfänger für Buchungsbenachrichtigungen vorgeschlagen.</p>'
        . ($id && $member['email'] === '' ? '<p class="help"><strong>Noch keine E-Mail-Adresse:</strong> Anmeldung bisher mit „' . e($member['username']) . '“. Nach dem Speichern gilt die E-Mail-Adresse.</p>' : '')
        . '</div>';
    if (!$id) {
        $html .= '<div class="field"><label for="password">Vorläufiges Passwort</label><input type="text" id="password" name="password" autocomplete="off" minlength="' . User::MIN_PASSWORD . '" placeholder="leer lassen = automatisch erzeugen"><p class="help">Muss beim ersten Anmelden geändert werden.</p></div>';
    } else {
        $html .= '<div class="field"><span class="label">Status</span><label class="toggle"><input type="checkbox" name="active" value="1"' . ((int) $member['active'] ? ' checked' : '') . '> Konto aktiv</label>'
            . '<p class="help">Gesperrte Mitarbeiter können sich nicht anmelden. Ihre Buchungsseiten bleiben erreichbar, solange die Aktionen aktiv sind.</p></div>';
    }
    $html .= '</div>' . (!$id ? '<input type="hidden" name="active" value="1">' : '')
        . '<div class="button-row"><button class="btn primary" type="submit" name="save" value="1">' . ($id ? 'Speichern' : 'Mitarbeiter anlegen') . '</button></div></form>';

    if ($id) {
        $full = User::find($id);
        $eventTypes = Db::all('SELECT a.id, a.title, a.slug, a.active,
                (SELECT COUNT(*) FROM bookings b WHERE b.event_type_id = a.id AND b.status = \'confirmed\' AND b.end > ?) AS upcoming
            FROM event_types a WHERE a.user_id = ? ORDER BY a.active DESC, a.id DESC', [time(), $id]);

        $html .= '<section class="block"><h2>Anmeldung</h2>'
            . '<table class="list status"><tbody>'
            . '<tr><th>Letzte Anmeldung</th><td>' . ($full['last_login'] ? date('d.m.Y H:i', (int) $full['last_login']) : 'noch nie') . '</td></tr>'
            . '<tr><th>Passwort</th><td>' . ((int) $full['must_change_password'] ? '<span class="badge-grey">vorläufig – Wechsel ausstehend</span>' : '<span class="badge-green">selbst gewählt</span>') . '</td></tr>'
            . '<tr><th>Kalender</th><td>' . ($full['calendar_url'] !== '' ? e($full['calendar_url']) : '<span class="badge-grey">keiner eingetragen</span>')
            . ($full['conflict_urls'] !== '' ? '<br><span class="muted">+ ' . count(array_filter(array_map('trim', preg_split('/\R/', $full['conflict_urls'])))) . ' weitere(r) für belegte Zeiten</span>' : '') . '</td></tr>'
            . '<tr><th>Kalender-Zugang</th><td>' . ($full['caldav_user'] !== '' ? '<span class="badge-green">hinterlegt</span> für <strong>' . e($full['caldav_user']) . '</strong>' : '<span class="badge-grey">nicht hinterlegt</span>') . '</td></tr>'
            . '</tbody></table>'
            . '<form method="post" action="?s=users" class="button-row">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<button class="btn" name="reset_password" value="1" data-confirm="Neues vorläufiges Passwort für ' . e($full['name']) . ' erzeugen? Das bisherige Passwort gilt dann nicht mehr.">Passwort zurücksetzen</button>'
            . ($full['caldav_user'] !== '' ? '<button class="btn" name="remove_caldav" value="1" data-confirm="Kalender-Zugang entfernen? Termine dieses Mitarbeiters können dann nicht mehr in den Kalender eingetragen werden.">Kalender-Zugang entfernen</button>' : '')
            . '</form></section>';

        $html .= '<section class="block"><h2>Aktionen dieses Mitarbeiters</h2>';
        if (!$eventTypes) {
            $html .= '<p class="muted">Noch keine Aktionen angelegt.</p>';
        } else {
            $html .= '<ul class="event-type-list">';
            foreach ($eventTypes as $a) {
                $html .= '<li><strong>' . e($a['title']) . '</strong> ' . ((int) $a['active'] ? '<span class="badge-green">aktiv</span>' : '<span class="badge-grey">inaktiv</span>')
                    . ' · ' . (int) $a['upcoming'] . ' kommende Buchung(en) · <a href="' . e(event_type_url($a)) . '" target="_blank" rel="noopener">Buchungsseite</a></li>';
            }
            $html .= '</ul><p class="help">Die Aktionen selbst bearbeitet der Mitarbeiter im Terminplaner.</p>';
        }
        $html .= '</section>';

        $other = Db::all('SELECT id, name, username, email FROM users WHERE id <> ? ORDER BY name', [$id]);
        $html .= '<form method="post" action="?s=users" class="block danger-zone">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><h2>Mitarbeiter löschen</h2>';
        if ($eventTypes) {
            if (!$other) {
                $html .= '<p>Der Mitarbeiter hat ' . count($eventTypes) . ' Aktion(en). Legen Sie zuerst einen weiteren Mitarbeiter an, der sie übernimmt, oder sperren Sie das Konto stattdessen.</p></form>';
            } else {
                $html .= '<p>Die ' . count($eventTypes) . ' Aktion(en) samt Buchungen gehen an:</p><div class="field"><select name="transfer_to" required aria-label="Aktionen übertragen an"><option value="">Bitte wählen …</option>';
                foreach ($other as $o) {
                    $html .= '<option value="' . $o['id'] . '">' . e($o['name'] . ' (' . ($o['email'] !== '' ? $o['email'] : $o['username']) . ')') . '</option>';
                }
                $html .= '</select><p class="help">Neue Kalendereinträge laufen dann über den Kalender-Zugang des neuen Mitarbeiters. Die Kalender-Adressen der Aktionen ggf. anpassen.</p></div>';
            }
        } else {
            $html .= '<p>Der Mitarbeiter hat keine Aktionen.</p>';
        }
        if (!$eventTypes || $other) {
            $html .= '<button class="btn danger" name="delete" value="1" data-confirm="' . e($full['name']) . ' wirklich löschen?">Mitarbeiter löschen</button></form>';
        }
    }
    admin_page($title, $html, 'users');
    exit;
}

if ($s === 'settings') {
    $html = '<h1>Einstellungen</h1><form method="post" action="?s=settings" class="block">' . csrf_field() . '<h2>Darstellung & Texte</h2>';
    foreach (SETTINGS as $k => [$label, $help]) {
        $value = setting($k);
        $html .= '<div class="field"><label for="setting-' . $k . '">' . e($label) . '</label>';
        if (in_array($k, ['contact_note', 'footer'], true)) {
            $html .= '<textarea id="setting-' . $k . '" name="settings[' . $k . ']" rows="3">' . e($value) . '</textarea>';
        } elseif ($k === 'color') {
            $html .= '<input type="color" id="setting-' . $k . '" name="settings[' . $k . ']" value="' . e(accentColor()) . '">';
        } else {
            $html .= '<input type="' . (str_ends_with($k, '_url') ? 'url' : 'text') . '" id="setting-' . $k . '" name="settings[' . $k . ']" value="' . e($value) . '">';
        }
        $html .= ($help !== '' ? '<p class="help">' . e($help) . '</p>' : '') . '</div>';
    }
    $html .= '<div class="field"><label class="toggle"><input type="checkbox" name="settings[overview]" value="1"' . (setting('overview') === '1' ? ' checked' : '') . '> '
        . 'Startseite listet alle aktiven Aktionen auf</label><p class="help">Sonst ist jede Aktion nur über ihren eigenen Link erreichbar.</p></div>';

    $fromConfig = parse_embed_origins((array) config()['embed_allowed'])[0];
    $html .= '<h2>Einbettung</h2><div class="field"><label for="setting-embed_allowed">Einbetten erlaubt für</label>'
        . '<textarea id="setting-embed_allowed" name="settings[embed_allowed]" rows="3" placeholder="https://cloud.example.de">' . e(setting('embed_allowed')) . '</textarea>'
        . '<p class="help">Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen, z. B. die Nextcloud für die App „Externe Seiten“. '
        . 'Eine Adresse pro Zeile; es zählt nur der Teil bis zum ersten / nach dem Host, <code>https://*.example.de</code> erlaubt alle Subdomains. '
        . 'Leer = nur unter der eigenen Adresse. Die Buchungsseiten dürfen immer überall eingebettet werden.'
        . ($fromConfig ? ' Zusätzlich aus der Konfiguration: ' . e(implode(', ', $fromConfig)) . '.' : '') . '</p></div>'
        . '<div class="toolbar"><button class="btn primary" type="submit">Speichern</button></div></form>';

    require __DIR__ . '/../../src/admin_payments.php';
    $html .= admin_payments_html();

    // Systemstatus
    $cfg = config();
    $status = [
        ['PHP-Version', PHP_VERSION, version_compare(PHP_VERSION, '8.1', '>=')],
        ['Datenverzeichnis beschreibbar', $cfg['data_dir'], is_writable($cfg['data_dir'])],
        ['config.php vorhanden', is_file(PB_ROOT . '/config.php') ? 'ja' : 'nein (Standardwerte)', is_file(PB_ROOT . '/config.php')],
        ['Schlüssel für Kalender-Passwörter', User::encryptionReady() ? 'hinterlegt' : 'fehlt (config.php → secret_key)', User::encryptionReady()],
        ['Zentraler Kalender-Zugang (Ersatz, optional)', (string) $cfg['caldav']['user'] !== '' ? $cfg['caldav']['user'] : 'keiner – jeder Mitarbeiter nutzt seinen eigenen', true],
        ['Mailversand', !empty($cfg['mail']['test_mode']) ? 'Testmodus (Mails nur im Protokoll)' : ((string) $cfg['mail']['smtp_host'] !== '' ? 'SMTP ' . $cfg['mail']['smtp_host'] : 'PHP mail()'), empty($cfg['mail']['test_mode'])],
        ['Absender', $cfg['mail']['sender'], filter_var($cfg['mail']['sender'], FILTER_VALIDATE_EMAIL) !== false],
        ['Einbettung Terminplaner und Admin erlaubt für', embed_allowed() ? implode(', ', embed_allowed()) : 'nur gleiche Adresse', (bool) embed_allowed()],
    ];
    $html .= '<section class="block"><h2>System</h2><p class="help">Diese Werte stehen in <code>config.php</code> bzw. in den Umgebungsvariablen und werden dort geändert (die Einbettung auch oben).</p><table class="list status"><tbody>';
    foreach ($status as [$l, $value, $ok]) {
        $html .= '<tr><th>' . e($l) . '</th><td><span class="' . ($ok ? 'badge-green' : 'badge-grey') . '">' . ($ok ? '✓' : '!') . '</span> ' . e($value) . '</td></tr>';
    }
    $html .= '</tbody></table>'
        . '<form method="post" action="?s=settings" class="inline">' . csrf_field()
        . '<label for="test_mail_to">Testmail senden an</label> <input type="email" id="test_mail_to" name="test_mail_to" required> '
        . '<button class="btn small" name="test_mail" value="1">Senden</button></form></section>';

    $mails = glob($cfg['data_dir'] . '/mails/*.eml') ?: [];
    if ($mails) {
        rsort($mails);
        $html .= '<section class="block" id="mails"><h2>Mail-Protokoll (Testmodus)</h2><ul class="mail-list">';
        foreach (array_slice($mails, 0, 30) as $m) {
            $header = (string) file_get_contents($m, false, null, 0, 2000);
            preg_match('/^Subject: (.*)$/m', $header, $su);
            preg_match('/^To: (.*)$/m', $header, $to);
            $html .= '<li><a href="?s=mail&amp;file=' . e(basename($m)) . '">' . e(iconv_mime_decode(trim($su[1] ?? '(ohne Betreff)'), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')) . '</a>'
                . ' <span class="muted">an ' . e(trim($to[1] ?? '')) . ' · ' . date('d.m. H:i', (int) filemtime($m)) . '</span></li>';
        }
        $html .= '</ul></section>';
    }
    admin_page('Einstellungen', $html, 'settings');
    exit;
}


// Standard: Mitarbeiterliste
$list = Db::all('SELECT n.*,
        (SELECT COUNT(*) FROM event_types a WHERE a.user_id = n.id) AS event_types,
        (SELECT COUNT(*) FROM event_types a WHERE a.user_id = n.id AND a.active = 1) AS active_event_types,
        (SELECT COUNT(*) FROM bookings b JOIN event_types a ON a.id = b.event_type_id WHERE a.user_id = n.id AND b.status = \'confirmed\' AND b.end > ?) AS upcoming
    FROM users n ORDER BY n.active DESC, n.name', [time()]);
$orphaned = (int) Db::value('SELECT COUNT(*) FROM event_types WHERE user_id IS NULL OR user_id NOT IN (SELECT id FROM users)');

$html = '<div class="title-row"><h1>Mitarbeiter</h1><a class="btn primary" href="?s=users&amp;new=1">+ Neuer Mitarbeiter</a></div>'
    . '<p class="help">Mitarbeiter melden sich im Terminplaner an: <a href="' . e(planner_url()) . '" target="_blank" rel="noopener">' . e(planner_url()) . '</a>. Jeder sieht dort nur seine eigenen Aktionen und Buchungen.</p>';
if (!User::encryptionReady()) {
    $html .= '<div class="alert warning">In config.php fehlt der „secret_key“ (PB_SECRET_KEY). Ohne ihn können Mitarbeiter keinen eigenen Kalender-Zugang speichern. Erzeugen mit <code>php -r \'echo base64_encode(random_bytes(32)), PHP_EOL;\'</code></div>';
}
if ($orphaned > 0) {
    $html .= '<form method="post" action="?s=users" class="alert warning assign">' . csrf_field()
        . '<span>' . $orphaned . ' Aktion(en) sind keinem Mitarbeiter zugeordnet und tauchen in keinem Terminplaner auf.</span>';
    if ($list) {
        $html .= '<select name="target" required aria-label="Mitarbeiter"><option value="">Mitarbeiter wählen …</option>';
        foreach ($list as $member) {
            $html .= '<option value="' . $member['id'] . '">' . e($member['name']) . '</option>';
        }
        $html .= '</select><button class="btn small" name="assign" value="1">Zuordnen</button>';
    } else {
        $html .= ' <span>Legen Sie zuerst einen Mitarbeiter an.</span>';
    }
    $html .= '</form>';
}
if (!$list) {
    $html .= '<div class="empty-block"><p>Noch keine Mitarbeiter angelegt.</p><a class="btn primary" href="?s=users&amp;new=1">Ersten Mitarbeiter anlegen</a></div>';
} else {
    $html .= '<div class="table-scroll"><table class="list"><thead><tr><th>Mitarbeiter</th><th>Status</th><th>Kalender</th><th>Aktionen</th><th>Kommende Buchungen</th><th>Letzte Anmeldung</th><th></th></tr></thead><tbody>';
    foreach ($list as $member) {
        $status = !(int) $member['active'] ? '<span class="badge-red">gesperrt</span>'
            : ((int) $member['must_change_password'] ? '<span class="badge-grey">noch nicht angemeldet</span>' : '<span class="badge-green">aktiv</span>');
        $html .= '<tr><td><a href="?s=users&amp;id=' . $member['id'] . '"><strong>' . e($member['name']) . '</strong></a><br><span class="muted">' . ($member['email'] !== '' ? e($member['email']) : 'keine E-Mail-Adresse · Anmeldung mit „' . e($member['username']) . '“') . '</span></td>'
            . '<td>' . $status . '</td>'
            . '<td>' . ($member['caldav_user'] !== '' ? '<span class="badge-green">✓</span>' : '<span class="badge-grey">–</span>') . '</td>'
            . '<td>' . (int) $member['active_event_types'] . ' aktiv<br><span class="muted">' . (int) $member['event_types'] . ' insgesamt</span></td>'
            . '<td>' . (int) $member['upcoming'] . '</td>'
            . '<td>' . ($member['last_login'] ? date('d.m.Y H:i', (int) $member['last_login']) : '<span class="muted">nie</span>') . '</td>'
            . '<td class="actions-cell"><a class="btn small" href="?s=users&amp;id=' . $member['id'] . '">Bearbeiten</a></td></tr>';
    }
    $html .= '</tbody></table></div>';
}
admin_page('Mitarbeiter', $html, 'users');
