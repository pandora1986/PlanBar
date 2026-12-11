<?php
declare(strict_types=1);

function accentColor(): string
{
    $f = setting('color', '#1f6f8b');
    return preg_match('/^#[0-9a-fA-F]{6}$/', $f) ? $f : '#1f6f8b';
}

function asset(string $file): string
{
    $path = __DIR__ . '/../public/assets/' . $file;
    $v = is_file($path) ? (string) filemtime($path) : PB_VERSION;
    return base_url() . '/assets/' . $file . '?v=' . $v;
}

/**
 * Öffentliche Seite ausgeben.
 * @param array{schritte?:array<string,string>,aktiv?:string,breit?:bool,vorlage?:?array,vorspann?:string,skript?:string} $opt
 */
function page(string $title, string $content, array $opt = []): void
{
    $template = array_key_exists('template', $opt) ? $opt['template'] : Templates::active();
    $company = $template && $template['company'] !== '' ? $template['company'] : setting('company');
    $logo = $template && $template['logo_url'] !== '' ? $template['logo_url'] : setting('logo_url');
    $steps = '';
    if (!empty($opt['steps'])) {
        $steps = '<ol class="schritte" aria-label="Fortschritt">';
        $reached = true;
        $nr = 1;
        foreach ($opt['steps'] as $key => $label) {
            $active = $key === ($opt['active'] ?? '');
            $class = $active ? 'aktiv' : ($reached ? 'erledigt' : ''); // CSS-Klassen
            $steps .= '<li class="' . $class . '"' . ($active ? ' aria-current="step"' : '') . '><span class="nr">' . $nr++ . '</span><span class="label">' . e($label) . '</span></li>';
            if ($active) {
                $reached = false;
            }
        }
        $steps .= '</ol>';
    }
    $footerLinks = [];
    if (($u = setting('imprint_url')) !== '') {
        $footerLinks[] = '<a href="' . e($u) . '" target="_blank" rel="noopener">Impressum</a>';
    }
    if (($u = setting('privacy_url')) !== '') {
        $footerLinks[] = '<a href="' . e($u) . '" target="_blank" rel="noopener">Datenschutz</a>';
    }
    $footer = setting('footer');
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title . ($company !== '' ? ' – ' . $company : '')) ?></title>
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<style>:root{--akzent:<?= accentColor() ?>}</style>
<?php if ($template): ?><style><?= Templates::css($template) ?></style><?php endif ?>
<?php if (!empty($opt['script'])): ?><script src="<?= e(asset($opt['script'])) ?>" defer></script><?php endif ?>
</head>
<body<?= $template ? ' class="vorlage vorlage-' . (int) ($template['id'] ?? 0) . '"' : '' ?>>
<?= $opt['preamble'] ?? '' ?>
<div class="rahmen">
<header class="kopf">
<?php if ($logo !== ''): ?><img class="logo" src="<?= e($logo) ?>" alt="<?= e($company) ?>"><?php elseif ($company !== ''): ?><span class="firma"><?= e($company) ?></span><?php endif ?>
</header>
<?= $steps ?>
<main class="karte<?= !empty($opt['wide']) ? ' breit' : '' ?>">
<?= $content ?>
</main>
<footer class="fuss">
<?php if ($footer !== ''): ?><div><?= paragraph($footer) ?></div><?php endif ?>
<?php if ($footerLinks): ?><nav><?= implode(' · ', $footerLinks) ?></nav><?php endif ?>
</footer>
</div>
</body>
</html>
<?php
}

function admin_page(string $title, string $content, string $active = ''): void
{
    $area = defined('PB_AREA') ? PB_AREA : 'planner';
    $nav = $area === 'admin'
        ? ['users' => 'Mitarbeiter', 'templates' => 'Templates', 'settings' => 'Einstellungen']
        : ['event_types' => 'Aktionen', 'bookings' => 'Buchungen', 'profile' => 'Profil'];
    $badge = $area === 'admin' ? 'Nutzerverwaltung' : 'Terminplaner';
    $loggedIn = !empty($_SESSION['logged_in']) && empty($_SESSION['must_change_password']);
    $who = (string) ($_SESSION['display_name'] ?? '');
    $messages = $_SESSION['messages'] ?? [];
    unset($_SESSION['messages']);
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title) ?> – <?= e($badge) ?></title>
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('admin.css')) ?>">
<style>:root{--akzent:<?= accentColor() ?>}</style>
<script src="<?= e(asset('admin.js')) ?>" defer></script>
</head>
<body class="admin">
<header class="admin-kopf">
<a class="marke" href="./"><?= e($badge) ?></a>
<?php if ($loggedIn): ?>
<nav>
<?php foreach ($nav as $k => $l): ?><a href="?s=<?= $k ?>"<?= $k === $active ? ' class="aktiv" aria-current="page"' : '' ?>><?= e($l) ?></a><?php endforeach ?>
</nav>
<?php endif ?>
<?php if (!empty($_SESSION['logged_in'])): ?>
<form method="post" action="?s=logout" class="abmelden"><?php if ($who !== ''): ?><span class="wer"><?= e($who) ?></span> <?php endif ?><?= csrf_field() ?><button type="submit" class="link">Abmelden</button></form>
<?php endif ?>
</header>
<main class="admin-inhalt">
<?php foreach ($messages as [$type, $text]): ?><div class="meldung <?= e($type) ?>" role="status"><?= e($text) ?></div><?php endforeach ?>
<?= $content ?>
</main>
</body>
</html>
<?php
}

function message(string $type, string $text): void
{
    $_SESSION['messages'][] = [$type, $text];
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= random(24);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function check_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        admin_page('Sitzung abgelaufen', '<h1>Sitzung abgelaufen</h1><p>Bitte laden Sie die Seite neu und versuchen Sie es noch einmal.</p><p><a class="knopf" href="./">Zur Übersicht</a></p>');
        exit;
    }
}

/**
 * Terminauswahl: Monatskalender mit hervorgehobenen freien Tagen, daneben die Uhrzeiten des gewählten Tags.
 * Ohne JavaScript schicken Tag- und Monatsknöpfe das Formular ab (Felder „tag“ bzw. „monat“),
 * mit assets/booking.js wird ohne Neuladen umgeschaltet. Ein Klick auf eine Uhrzeit sendet „slot“.
 *
 * @param list<array{beginn:int,frei?:int}> $frei freie Termine, aufsteigend
 * @param string $tag   gewünschter Tag (Y-m-d), sonst Tag des gewählten Termins bzw. erster freier Tag
 * @param string $monat angezeigter Monat (Y-m); ohne gültigen Tag wird dessen erster freier Tag gewählt
 */
function slot_picker_html(array $free, int $slot = 0, string $day = '', string $month = '', bool $multiple = false): string
{
    $days = [];
    foreach ($free as $s) {
        $days[local((int) $s['start'])->format('Y-m-d')][] = $s;
    }
    if (!$days) {
        return '';
    }
    // Alle Monate vom ersten bis zum letzten freien Tag
    $months = [];
    $m = new DateTimeImmutable(substr((string) array_key_first($days), 0, 7) . '-01', tz());
    $until = new DateTimeImmutable(substr((string) array_key_last($days), 0, 7) . '-01', tz());
    for (; $m <= $until; $m = $m->modify('+1 month')) {
        $months[$m->format('Y-m')] = $m;
    }
    $monthValid = isset($months[$month]);
    if (!isset($days[$day])) {
        $day = '';
        if ($monthValid) {
            foreach (array_keys($days) as $t) {
                if (str_starts_with($t, $month . '-')) {
                    $day = $t;
                    break;
                }
            }
        }
        if ($day === '' && $slot > 0 && isset($days[local($slot)->format('Y-m-d')])) {
            $day = local($slot)->format('Y-m-d');
        }
        if ($day === '') {
            $day = (string) array_key_first($days);
        }
    }
    if (!$monthValid) {
        $month = substr($day, 0, 7);
    }

    $key = array_keys($months);
    $h = '<div class="terminwahl"><div class="kalender">';
    foreach ($key as $i => $k) {
        $first = $months[$k];
        $nav = function (int $j, string $class, string $chars, string $text) use ($key): string {
            return isset($key[$j])
                ? '<button type="submit" name="month" value="' . $key[$j] . '" class="monat-nav ' . $class . '" formnovalidate aria-label="' . $text . '">' . $chars . '</button>'
                : '<span class="monat-nav ' . $class . '" aria-hidden="true"></span>';
        };
        $h .= '<div class="monat" data-monat="' . $k . '"' . ($k === $month ? '' : ' hidden') . '>'
            . '<div class="monat-kopf">' . $nav($i - 1, 'zurueck', '‹', 'Vorheriger Monat')
            . '<span class="monat-name">' . PB_MONTHS[(int) $first->format('n')] . ' ' . $first->format('Y') . '</span>'
            . $nav($i + 1, 'vor', '›', 'Nächster Monat') . '</div>'
            . '<table class="monat-tabelle"><thead><tr>';
        foreach (PB_WEEKDAYS_SHORT as $nr => $short) {
            $h .= '<th scope="col" abbr="' . PB_WEEKDAYS[$nr] . '">' . $short . '</th>';
        }
        $h .= '</tr></thead><tbody><tr>';
        $offset = (int) $first->format('N') - 1;
        $h .= str_repeat('<td></td>', $offset);
        $count = (int) $first->format('t');
        for ($d = 1; $d <= $count; $d++) {
            $column = ($offset + $d - 1) % 7;
            if ($column === 0 && $d > 1) {
                $h .= '</tr><tr>';
            }
            $date = $k . '-' . sprintf('%02d', $d);
            if (isset($days[$date])) {
                $n = count($days[$date]);
                $to = $date === $day;
                $h .= '<td><button type="submit" name="day" value="' . $date . '" class="tag-knopf' . ($to ? ' ausgewaehlt' : '') . '"'
                    . ' aria-pressed="' . ($to ? 'true' : 'false') . '" formnovalidate'
                    . ' aria-label="' . e(date_long((int) $days[$date][0]['start']) . ': ' . $n . ($n === 1 ? ' freier Termin' : ' freie Termine')) . '">' . $d . '</button></td>';
            } else {
                $h .= '<td><span class="tag-leer' . ($column >= 5 ? ' wochenende' : '') . '">' . $d . '</span></td>';
            }
        }
        $h .= str_repeat('<td></td>', (7 - ($offset + $count) % 7) % 7) . '</tr></tbody></table></div>';
    }
    $h .= '<ul class="legende" aria-hidden="true"><li><span class="muster frei"></span>Freie Termine</li>'
        . '<li><span class="muster ausgewaehlt"></span>Ausgewählter Tag</li></ul></div>';

    $h .= '<div class="zeiten">';
    foreach ($days as $t => $list) {
        $h .= '<section class="zeiten-tag" data-tag="' . $t . '"' . ($t === $day ? '' : ' hidden') . '>'
            . '<h2>Freie Termine am <span class="datum">' . e(date_long((int) $list[0]['start'])) . '</span></h2><div class="slots">';
        foreach ($list as $s) {
            $b = (int) $s['start'];
            $h .= '<button type="submit" name="slot" value="' . $b . '" class="slot' . ($b === $slot ? ' aktiv' : '') . '"'
                . ' aria-label="' . e(date_long($b) . ', ' . timeOfDay($b) . ' Uhr') . '">'
                . timeOfDay($b) . ($multiple ? '<small>' . (int) ($s['free'] ?? 1) . ' frei</small>' : '') . '</button>';
        }
        $h .= '</div></section>';
    }
    return $h . '</div></div>';
}
