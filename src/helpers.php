<?php
declare(strict_types=1);

const PB_WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];
const PB_WEEKDAYS_SHORT = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];
const PB_MONTHS = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni', 7 => 'Juli',
    8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];

function e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tz(): DateTimeZone
{
    static $tz = null;
    return $tz ??= new DateTimeZone(config()['timezone']);
}

function local(int $ts): DateTimeImmutable
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(tz());
}

/** „Samstag, 17. Januar 2026“ */
function date_long(int $ts): string
{
    $d = local($ts);
    return PB_WEEKDAYS[(int) $d->format('N')] . ', ' . $d->format('j') . '. ' . PB_MONTHS[(int) $d->format('n')] . ' ' . $d->format('Y');
}

/** „Sa, 17.01.“ */
function date_short(int $ts): string
{
    $d = local($ts);
    return PB_WEEKDAYS_SHORT[(int) $d->format('N')] . ', ' . $d->format('d.m.');
}

function timeOfDay(int $ts): string
{
    return local($ts)->format('H:i');
}

/** „Samstag, 17. Januar 2026, 08:00–08:45 Uhr“ */
function slot_text(int $start, int $end): string
{
    return date_long($start) . ', ' . timeOfDay($start) . '–' . timeOfDay($end) . ' Uhr';
}

/** Datum Y-m-d → „17.01.2026“ */
function date_de(string $ymd): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    return $d ? $d->format('d.m.Y') : $ymd;
}

/**
 * Einstellung aus der Nutzerverwaltung. Reihenfolge: gespeicherter Wert → Vorgabe aus config.php bzw.
 * Umgebungsvariable (config()['presets'], im Docker-Image PB_COMPANY, PB_COLOR …) → $default.
 */
function setting(string $key, string $default = ''): string
{
    $all = load_settings();
    if (array_key_exists($key, $all) && $all[$key] !== '') {
        return $all[$key];
    }
    $preset = trim((string) (config()['presets'][$key] ?? ''));
    return $preset !== '' ? $preset : $default;
}

function load_settings(bool $new = false): array
{
    static $values = null;
    if ($values === null || $new) {
        $values = [];
        foreach (Db::all('SELECT name, value FROM settings') as $row) {
            $values[$row['name']] = (string) $row['value'];
        }
    }
    return $values;
}

function set_setting(string $key, string $value): void
{
    Db::execute('INSERT INTO settings (name, value) VALUES (?, ?)
        ON CONFLICT(name) DO UPDATE SET value = excluded.value', [$key, $value]);
    load_settings(true);
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Passt der Host-Header (mit oder ohne Port) zu einem vertrauten Host? */
function is_trusted_host(string $host, array $trusted): bool
{
    $name = strtolower((string) preg_replace('~:\d{1,5}$~D', '', $host));
    return $name !== '' && in_array($name, array_map(static fn ($t) => strtolower(trim((string) $t)), $trusted), true);
}

/** Einträge in trusted_hosts, die kein reiner Hostname bzw. keine IP sind und deshalb nie passen. */
function invalid_trusted_hosts(array $trusted): array
{
    return array_values(array_filter(
        array_map(static fn ($t) => trim((string) $t), $trusted),
        static fn (string $t) => !preg_match('~^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)$~iD', $t)
    ));
}

/** Absolute Adresse des Webroots ohne „/“ am Ende. */
function base_url(): string
{
    $fixed = rtrim((string) config()['base_url'], '/');
    if ($fixed !== '') {
        return $fixed;
    }
    if (PHP_SAPI === 'cli') {
        return 'http://localhost';
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $path = preg_replace('~/(admin|planer|api)$~', '', $path);
    return (is_https() ? 'https' : 'http') . '://' . $host . rtrim($path, '/');
}

function event_type_url(array $eventType): string
{
    return base_url() . '/' . rawurlencode($eventType['slug']);
}

/** Freitext → HTML: Absätze, Zeilenumbrüche, Links, **fett**. */
function paragraph(string $text): string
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
function throttle(string $kind, int $max, int $seconds, bool $increment = true): bool
{
    $now = time();
    Db::execute('DELETE FROM throttle WHERE time < ?', [$now - 86400]);
    $count = (int) Db::value('SELECT COUNT(*) FROM throttle WHERE kind = ? AND ip = ? AND time > ?',
        [$kind, client_ip(), $now - $seconds]);
    if ($count >= $max) {
        return false;
    }
    if ($increment) {
        Db::execute('INSERT INTO throttle (kind, ip, time) VALUES (?, ?, ?)', [$kind, client_ip(), $now]);
    }
    return true;
}

function reset_throttle(string $kind): void
{
    Db::execute('DELETE FROM throttle WHERE kind = ? AND ip = ?', [$kind, client_ip()]);
}

function random(int $bytes = 16): string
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
function parse_embed_origins(string|array $input): array
{
    $parts = is_array($input) ? $input : (preg_split('/[\s,;]+/', $input) ?: []);
    $valid = $invalid = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        if (preg_match('~^(https?)://((?:\*\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*)(:\d{1,5})?(?:[/?#]\S*)?$~iD', $part, $m)) {
            $origin = strtolower($m[1] . '://' . $m[2]) . ($m[3] ?? '');
            $valid[$origin] = $origin;
        } else {
            $invalid[] = $part;
        }
    }
    return [array_values($valid), $invalid];
}

/**
 * Adressen, unter denen Terminplaner und Nutzerverwaltung eingebettet werden dürfen:
 * Einstellung der Nutzerverwaltung plus optional config.php bzw. PB_EMBED_ALLOWED.
 * @return list<string>
 */
function embed_allowed(): array
{
    try {
        $saved = load_settings()['embed_allowed'] ?? '';
    } catch (Throwable) {
        $saved = ''; // ohne Datenbank nur die Konfiguration
    }
    return parse_embed_origins([...(array) config()['embed_allowed'], ...parse_embed_origins($saved)[0]])[0];
}

/**
 * Sicherheits-Header. Öffentliche Seiten dürfen überall eingebettet werden (Webseite des Kunden,
 * Nextcloud „Externe Seiten“), Terminplaner und Nutzerverwaltung nur unter den Adressen aus embed_allowed().
 */
function security_header(bool $admin): void
{
    if ($admin) {
        $allowed = embed_allowed();
        $ancestors = "'self'" . ($allowed ? ' ' . implode(' ', $allowed) : '');
        header('Cache-Control: no-store');
    } else {
        $ancestors = '*';
    }
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline'; "
        // Anmeldung mit Online-Zahlung: Nach dem Absenden leitet PlanBar zur Zahlseite von Stripe weiter (form-action gilt auch für die Weiterleitung)
        . "script-src 'self'; form-action 'self'" . ($admin ? '' : ' https://checkout.stripe.com') . "; base-uri 'none'; frame-ancestors $ancestors");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function log_error(string $text): void
{
    $dir = config()['data_dir'];
    @file_put_contents($dir . '/error.log', date('Y-m-d H:i:s') . ' ' . $text . "\n", FILE_APPEND | LOCK_EX);
}
