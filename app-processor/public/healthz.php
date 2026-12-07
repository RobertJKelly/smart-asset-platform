<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

try {
    App\Db::one('SELECT 1');
    json_response(['ok' => true, 'env_mode' => App\Config::envMode()]);
} catch (\Throwable $e) {
    error_log(json_encode(['severity' => 'ERROR', 'message' => 'healthz: ' . $e->getMessage()]));
    json_response(['ok' => false], 503);
}
