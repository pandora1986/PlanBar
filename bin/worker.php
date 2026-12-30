<?php
declare(strict_types=1);

/*
 * Hintergrundlauf für die Online-Zahlung: abgelaufene bzw. offene Zahlungen mit Stripe abgleichen (gibt reservierte Plätze frei,
 * falls ein Webhook fehlt) und Rechnungen bzw. Gutschriften in sevDesk anlegen oder nach Fehlern erneut versuchen.
 * Docker: Dienst „worker“ in deploy/docker-compose.yml (jede Minute). Webhosting: Cronjob jede Minute
 *   * * * * * php /pfad/bin/worker.php >> /pfad/var/worker.log 2>&1
 * Ohne aktive Online-Zahlung tut er nichts.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$lock = fopen(config()['data_dir'] . '/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // läuft schon
}
try {
    $count = Payments::work();
    if (array_sum($count) > 0 && in_array('-v', $argv, true)) {
        echo date('Y-m-d H:i:s') . ' ' . json_encode($count, JSON_UNESCAPED_UNICODE) . "\n";
    }
} catch (Throwable $e) {
    log_error('Worker: ' . $e->getMessage());
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
