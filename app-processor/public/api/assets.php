<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

use App\{Assets, View};

// Polled by the dashboard every few seconds; also usable as a JSON API.
if (isset($_GET['id'])) {
    $a = Assets::find((string)$_GET['id']);
    if ($a === null) {
        json_response(['error' => 'not found'], 404);
    }
    unset($a['storage_uri']);
    json_response(['asset' => $a, 'events' => Assets::events($a['id'])]);
}

$status = $_GET['status'] ?? null;
$service = $_GET['service'] ?? null;
$assets = Assets::recent(50, $status ?: null, $service ?: null);
$pending = count(array_filter($assets, static fn($a) => !in_array($a['status'], Assets::TERMINAL, true)));

$out = ['counts' => Assets::counts(), 'pending' => $pending];
if (($_GET['format'] ?? '') === 'rows') {
    $out['rows_html'] = View::assetRows($assets);
} else {
    $out['assets'] = $assets;
}
json_response($out);
