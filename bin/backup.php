<?php
declare(strict_types=1);

// Konsistente Kopie der SQLite-Datenbank (auch während des Betriebs).
// Aufruf: php bin/backup.php <zieldatei>   Exit 2 = noch keine Datenbank vorhanden.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/bootstrap.php';

$target = $argv[1] ?? '';
if ($target === '') {
    fwrite(STDERR, "Aufruf: php bin/backup.php <zieldatei>\n");
    exit(1);
}
$source = config()['data_dir'] . '/planbar.sqlite';
if (!is_file($source)) {
    fwrite(STDERR, "Noch keine Datenbank vorhanden: $source\n");
    exit(2);
}
if (file_exists($target)) {
    unlink($target);
}
$pdo = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA busy_timeout = 10000');
$st = $pdo->prepare('VACUUM INTO ?');
$st->execute([$target]);
echo "Gesichert: $target (" . filesize($target) . " Bytes)\n";
