<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$lock = fopen(config()['data_dir'] . '/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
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
