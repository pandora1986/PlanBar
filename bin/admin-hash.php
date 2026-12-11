<?php
declare(strict_types=1);

// Erzeugt einen Passwort-Hash für config.php → admin → password_hash (Docker: PB_ADMIN_PASSWORD_HASH in der .env).
// Aufruf: php bin/admin-hash.php   (fragt das Passwort ab)

if (PHP_SAPI !== 'cli') {
    exit;
}
// Einfacher: deploy/hetzner-deploy.sh admin-passwort (setzt den Hash in der .env und startet neu).
function read_hidden(string $question): string
{
    fwrite(STDOUT, $question);
    $tty = DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($tty) {
        system('stty -echo');
    }
    $pw = trim((string) fgets(STDIN));
    if ($tty) {
        system('stty echo');
    }
    fwrite(STDOUT, "\n");
    return $pw;
}
$pw = read_hidden('Neues Admin-Passwort: ');
if ($pw !== read_hidden('Noch einmal: ')) {
    fwrite(STDERR, "Die beiden Eingaben stimmen nicht überein.\n");
    exit(1);
}
if (strlen($pw) < 10) {
    fwrite(STDERR, "Bitte mindestens 10 Zeichen verwenden.\n");
    exit(1);
}
$hash = password_hash($pw, PASSWORD_DEFAULT);
fwrite(STDOUT, "config.php:  'password_hash' => '$hash',\n");
fwrite(STDOUT, ".env:        PB_ADMIN_PASSWORD_HASH='$hash'\n");
