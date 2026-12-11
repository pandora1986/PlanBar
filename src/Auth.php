<?php
declare(strict_types=1);

/** Sitzungen für die Bereiche „planner“ (Mitarbeiter, /planer/) und „admin“ (Nutzerverwaltung, /admin/). */
final class Auth
{
    private const EXPIRY = 8 * 3600;

    /** URL-Pfad je Bereich (öffentlich, bleibt deutsch: steht in Lesezeichen und in Nextcloud „Externe Seiten“). */
    private const PATHS = ['planner' => 'planer', 'admin' => 'admin'];

    public static function session(string $area): void
    {
        $https = is_https();
        session_name('pb_' . $area);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => (parse_url(base_url(), PHP_URL_PATH) ?: '') . '/' . self::PATHS[$area] . '/',
            'httponly' => true,
            'secure' => $https,
            // In Nextcloud „Externe Seiten“ läuft die Seite in einem iframe einer anderen Domain
            'samesite' => $https ? 'None' : 'Lax',
        ]);
        session_start();
        if (!empty($_SESSION['logged_in']) && time() - (int) ($_SESSION['last_seen'] ?? 0) > self::EXPIRY) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        if (!empty($_SESSION['logged_in'])) {
            $_SESSION['last_seen'] = time();
        }
    }

    public static function loggedIn(): bool
    {
        return !empty($_SESSION['logged_in']);
    }

    public static function login(array $data): void
    {
        session_regenerate_id(true);
        $_SESSION = ['logged_in' => true, 'last_seen' => time()] + $data;
    }

    public static function logout(): never
    {
        $_SESSION = [];
        session_destroy();
        redirect('./');
    }

    /** Drosselung prüfen; liefert Fehlermeldung oder null. */
    public static function locked(): ?string
    {
        return throttle('login', 5, 900, false) ? null : 'Zu viele Fehlversuche. Bitte warten Sie 15 Minuten.';
    }

    public static function failedAttempt(): string
    {
        throttle('login', 5, 900);
        usleep(500000);
        return 'Anmeldename oder Passwort ist falsch.';
    }

    public static function form(string $title, string $errors, string $note = '', string $field = 'Benutzername'): string
    {
        return '<form method="post" action="?s=login" class="schmal anmeldung">' . csrf_field()
            . '<h1>' . e($title) . '</h1>' . ($note !== '' ? '<p class="hilfe">' . e($note) . '</p>' : '')
            . ($errors ? '<div class="meldung fehler" role="alert">' . e($errors) . '</div>' : '')
            . '<div class="feld"><label for="benutzer">' . e($field) . '</label><input id="benutzer" name="user" autocomplete="username"' . ($field === 'Benutzername' ? '' : ' inputmode="email"') . ' required autofocus value="' . e($_POST['user'] ?? '') . '"></div>'
            . '<div class="feld"><label for="passwort">Passwort</label><input id="passwort" name="password" type="password" autocomplete="current-password" required></div>'
            . '<div class="aktionen links"><button class="knopf primaer" type="submit">Anmelden</button></div></form>';
    }
}
