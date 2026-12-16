<?php
declare(strict_types=1);

/* Bilder der Veranstaltungen ausliefern: image.php?n=<name>. Die Dateien liegen außerhalb des Webroots in <data_dir>/images/. */

require __DIR__ . '/../src/bootstrap.php';

$path = Event::imagePath((string) ($_GET['n'] ?? ''));
if ($path === null) {
    http_response_code(404);
    exit;
}
$type = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)];
header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Cross-Origin-Resource-Policy: cross-origin');
readfile($path);
