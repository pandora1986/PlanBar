<?php
declare(strict_types=1);

/** Mitarbeiter-Konten: Laden, Passwörter, verschlüsselte CalDAV-Zugangsdaten. */
final class User
{
    public const MIN_PASSWORD = 10;

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public static function byUsername(string $username): ?array
    {
        return Db::one('SELECT * FROM users WHERE username = ?', [self::loginName($username)]);
    }

    /** Anmeldename der Mitarbeiter = E-Mail-Adresse, klein geschrieben (Spalte benutzername). */
    public static function loginName(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function passwordErrors(string $pw): ?string
    {
        return mb_strlen($pw) < self::MIN_PASSWORD ? 'Das Passwort muss mindestens ' . self::MIN_PASSWORD . ' Zeichen lang sein.' : null;
    }

    /** Lesbares Zufallspasswort (ohne verwechselbare Zeichen). */
    public static function randomPassword(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $pw = '';
        for ($i = 0; $i < 14; $i++) {
            $pw .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $pw;
    }

    /** Ist ein Schlüssel für die Verschlüsselung der App-Passwörter hinterlegt? */
    public static function encryptionReady(): bool
    {
        return self::key() !== null;
    }

    private static function key(): ?string
    {
        $raw = trim((string) (config()['secret_key'] ?? ''));
        if ($raw === '') {
            return null;
        }
        return hash('sha256', $raw, true);
    }

    public static function encrypt(string $plaintext): string
    {
        $k = self::key();
        if ($k === null) {
            throw new RuntimeException('In config.php ist kein „secret_key“ hinterlegt.');
        }
        $iv = random_bytes(12);
        $day = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $day);
        if ($ct === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return 'v1:' . base64_encode($iv . $day . $ct);
    }

    public static function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $k = self::key();
        $raw = str_starts_with($value, 'v1:') ? base64_decode(substr($value, 3), true) : false;
        if ($k === null || $raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Gespeichertes App-Passwort kann nicht entschlüsselt werden (Schlüssel in config.php geändert?).');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new RuntimeException('Gespeichertes App-Passwort kann nicht entschlüsselt werden (Schlüssel in config.php geändert?).');
        }
        return $plain;
    }

    /**
     * CalDAV-Zugang für Kalenderzugriffe: der des Mitarbeiters, sonst der globale aus config.php.
     * @return array{0:string,1:string,2:string} [Benutzer, Passwort, Herkunft]
     */
    public static function caldavAccess(?int $userId): array
    {
        if ($userId) {
            $user = self::find($userId);
            if ($user && $user['caldav_user'] !== '' && $user['caldav_password'] !== '') {
                return [$user['caldav_user'], self::decrypt($user['caldav_password']), 'users'];
            }
        }
        $c = config()['caldav'];
        return [(string) $c['user'], (string) $c['password'], 'config'];
    }
}
