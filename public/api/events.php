<?php
declare(strict_types=1);

/*
 * Öffentliche Liste der Veranstaltungen als JSON, z. B. für den Abgleich mit einer Webseite.
 * Enthält veröffentlichte und abgesagte Veranstaltungen, die noch nicht vorbei sind, ohne personenbezogene Daten.
 *   GET /api/events.php    Aufbau siehe README, Abschnitt „Öffentliche Liste der Veranstaltungen“
 */

require __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=60');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('X-Robots-Tag: noindex');

try {
    $now = time();
    echo json_encode(['version' => Event::API_VERSION, 'generated' => local($now)->format('c'), 'events' => Event::publicList($now)],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    log_error('API Veranstaltungen: ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"Die Veranstaltungen können im Moment nicht geladen werden."}' . "\n";
}
