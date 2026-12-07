<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, Security, Storage, View};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}
Security::checkCsrf();
$id = (string)($_POST['id'] ?? '');
if (Assets::isUuid($id) && Assets::requeue($id)) {
    try {
        Storage::publishReprocess($id);
        View::flash('ok', 'Asset re-queued for processing.');
    } catch (\Throwable $e) {
        error_log(json_encode(['severity' => 'ERROR', 'message' => 'reprocess publish failed: ' . $e->getMessage()]));
        App\Db::exec("UPDATE assets SET status='failed', error_message='Could not re-queue (Pub/Sub unavailable)' WHERE id=?", [$id]);
        View::flash('error', 'Could not re-queue right now. Try again shortly.');
    }
} else {
    View::flash('error', 'Only failed assets can be reprocessed.');
}
redirect('/asset.php?id=' . rawurlencode($id));
