<?php
declare(strict_types=1);

const TB_WOCHENTAGE = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
const TB_WOCHENTAGE_KURZ = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
const TB_MONATE = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni', 7 => 'Juli',
    8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];

function e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tz(): DateTimeZone
{
    static $tz = null;
    return $tz ??= new DateTimeZone(config()['zeitzone']);
}

function lokal(int $ts): DateTimeImmutable
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(tz());
}

/** „Samstag, 17. Januar 2026“ */
function datum_lang(int $ts): string
{
    $d = lokal($ts);
    return TB_WOCHENTAGE[(int) $d->format('N')] . ', ' . $d->format('j') . '. ' . TB_MONATE[(int) $d->format('n')] . ' ' . $d->format('Y');
}

/** „Sa, 17.01.“ */
function datum_kurz(int $ts): string
{
    $d = lokal($ts);
    return TB_WOCHENTAGE_KURZ[(int) $d->format('N')] . ', ' . $d->format('d.m.');
}

function uhrzeit(int $ts): string
{
    return lokal($ts)->format('H:i');
}

/** „Samstag, 17. Januar 2026, 08:00–08:45 Uhr“ */
function termin_text(int $beginn, int $ende): string
{
    return datum_lang($beginn) . ', ' . uhrzeit($beginn) . '–' . uhrzeit($ende) . ' Uhr';
}

/** Datum Y-m-d → „17.01.2026“ */
function datum_de(string $ymd): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    return $d ? $d->format('d.m.Y') : $ymd;
}

/**
 * Einstellung aus der Nutzerverwaltung. Reihenfolge: gespeicherter Wert → Vorgabe aus config.php bzw.
 * Umgebungsvariable (config()['vorgaben'], im Docker-Image TB_FIRMA, TB_FARBE …) → $standard.
 */
function einstellung(string $schluessel, string $standard = ''): string
{
    $alle = einstellungen_laden();
    if (array_key_exists($schluessel, $alle) && $alle[$schluessel] !== '') {
        return $alle[$schluessel];
    }
    $vorgabe = trim((string) (config()['vorgaben'][$schluessel] ?? ''));
    return $vorgabe !== '' ? $vorgabe : $standard;
}

function einstellungen_laden(bool $neu = false): array
{
    static $werte = null;
    if ($werte === null || $neu) {
        $werte = [];
        foreach (Db::alle('SELECT schluessel, wert FROM einstellungen') as $z) {
            $werte[$z['schluessel']] = (string) $z['wert'];
        }
    }
    return $werte;
}

function einstellung_setzen(string $schluessel, string $wert): void
{
    Db::ausfuehren('INSERT INTO einstellungen (schluessel, wert) VALUES (?, ?)
        ON CONFLICT(schluessel) DO UPDATE SET wert = excluded.wert', [$schluessel, $wert]);
    einstellungen_laden(true);
}

function ist_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Passt der Host-Header (mit oder ohne Port) zu einem vertrauten Host? */
function host_vertraut(string $host, array $vertraut): bool
{
    $name = strtolower((string) preg_replace('~:\d{1,5}$~D', '', $host));
    return $name !== '' && in_array($name, array_map(static fn ($t) => strtolower(trim((string) $t)), $vertraut), true);
}

/** Einträge in vertraute_hosts, die kein reiner Hostname bzw. keine IP sind und deshalb nie passen. */
function ungueltige_vertraute_hosts(array $vertraut): array
{
    return array_values(array_filter(
        array_map(static fn ($t) => trim((string) $t), $vertraut),
        static fn (string $t) => !preg_match('~^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)$~iD', $t)
    ));
}

/** Absolute Adresse des Webroots ohne „/“ am Ende. */
function basis_url(): string
{
    $fest = rtrim((string) config()['basis_url'], '/');
    if ($fest !== '') {
        return $fest;
    }
    if (PHP_SAPI === 'cli') {
        return 'http://localhost';
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $pfad = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $pfad = preg_replace('~/(admin|planer)$~', '', $pfad);
    return (ist_https() ? 'https' : 'http') . '://' . $host . rtrim($pfad, '/');
}

function aktion_url(array $aktion): string
{
    return basis_url() . '/' . rawurlencode($aktion['slug']);
}

/** Freitext → HTML: Absätze, Zeilenumbrüche, Links, **fett**. */
function absatz(string $text): string
{
    $text = trim(str_replace("\r\n", "\n", $text));
    if ($text === '') {
        return '';
    }
    $html = '';
    foreach (preg_split("/\n{2,}/", $text) as $block) {
        $b = e($block);
        $b = preg_replace('~\*\*(.+?)\*\*~s', '<strong>$1</strong>', $b);
        $b = preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)])~', '<a href="$1" target="_blank" rel="noopener">$1</a>', $b);
        $b = preg_replace('~(?<![\w.+-])([\w.+-]+@[\w-]+\.[\w.-]+\w)~', '<a href="mailto:$1">$1</a>', $b);
        $html .= '<p>' . nl2br($b, false) . '</p>';
    }
    return $html;
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

/** Einfache Drosselung: true, wenn die Aktion noch erlaubt ist. Mit $zaehlen=false nur prüfen. */
function drossel(string $art, int $max, int $sekunden, bool $zaehlen = true): bool
{
    $jetzt = time();
    Db::ausfuehren('DELETE FROM drossel WHERE zeit < ?', [$jetzt - 86400]);
    $anzahl = (int) Db::wert('SELECT COUNT(*) FROM drossel WHERE art = ? AND ip = ? AND zeit > ?',
        [$art, client_ip(), $jetzt - $sekunden]);
    if ($anzahl >= $max) {
        return false;
    }
    if ($zaehlen) {
        Db::ausfuehren('INSERT INTO drossel (art, ip, zeit) VALUES (?, ?, ?)', [$art, client_ip(), $jetzt]);
    }
    return true;
}

function drossel_zuruecksetzen(string $art): void
{
    Db::ausfuehren('DELETE FROM drossel WHERE art = ? AND ip = ?', [$art, client_ip()]);
}

function zufall(int $bytes = 16): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

/**
 * Prüft Adressen für das Einbetten (CSP frame-ancestors). Erlaubt sind nur Herkünfte „https://host[:port]“
 * (auch http, auch „*.example.de“); ein Pfad wie /apps/external/1 wird abgeschnitten. Alles andere landet
 * in der Liste der ungültigen Einträge, damit nichts Fremdes in den Header gerät.
 * @param string|list<string> $eingabe  durch Komma, Leerzeichen oder Zeilenumbruch getrennt
 * @return array{0: list<string>, 1: list<string>}  [gültige Herkünfte, ungültige Einträge]
 */
function einbetten_pruefen(string|array $eingabe): array
{
    $teile = is_array($eingabe) ? $eingabe : (preg_split('/[\s,;]+/', $eingabe) ?: []);
    $gueltig = $ungueltig = [];
    foreach ($teile as $teil) {
        $teil = trim((string) $teil);
        if ($teil === '') {
            continue;
        }
        if (preg_match('~^(https?)://((?:\*\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*)(:\d{1,5})?(?:[/?#]\S*)?$~iD', $teil, $m)) {
            $herkunft = strtolower($m[1] . '://' . $m[2]) . ($m[3] ?? '');
            $gueltig[$herkunft] = $herkunft;
        } else {
            $ungueltig[] = $teil;
        }
    }
    return [array_values($gueltig), $ungueltig];
}

/**
 * Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen:
 * Einstellung der Nutzerverwaltung plus optional config.php bzw. TB_EINBETTEN_ERLAUBT.
 * @return list<string>
 */
function einbetten_erlaubt(): array
{
    try {
        $gespeichert = einstellungen_laden()['einbetten_erlaubt'] ?? '';
    } catch (Throwable) {
        $gespeichert = ''; // ohne Datenbank nur die Konfiguration
    }
    return einbetten_pruefen([...(array) config()['einbetten_erlaubt'], ...einbetten_pruefen($gespeichert)[0]])[0];
}

/**
 * Sicherheits-Header. Öffentliche Seiten dürfen überall eingebettet werden (Webseite des Kunden,
 * Nextcloud „Externe Seiten“), Terminplaner und Nutzerverwaltung nur unter den Adressen aus einbetten_erlaubt().
 */
function sicherheits_header(bool $admin): void
{
    if ($admin) {
        $erlaubt = einbetten_erlaubt();
        $vorfahren = "'self'" . ($erlaubt ? ' ' . implode(' ', $erlaubt) : '');
        header('Cache-Control: no-store');
    } else {
        $vorfahren = '*';
    }
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline'; "
        . "script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors $vorfahren");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

function weiterleiten(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function protokoll(string $text): void
{
    $dir = config()['daten_dir'];
    @file_put_contents($dir . '/fehler.log', date('Y-m-d H:i:s') . ' ' . $text . "\n", FILE_APPEND | LOCK_EX);
}
