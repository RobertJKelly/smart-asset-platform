<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Security, Uploads, View};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

// post_max_size exceeded => PHP silently empties $_POST/$_FILES. Detect it.
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $msg = 'File is too large. Maximum size is ' . human_bytes(App\Config::maxBytes()) . '.';
    if ($wantsJson) {
        json_response(['ok' => false, 'message' => $msg], 413);
    }
    View::flash('error', $msg);
    redirect('/');
}

Security::checkCsrf();
$result = Uploads::handle($_FILES['file'] ?? [], (string)($_POST['service'] ?? 'general'));

if ($wantsJson) {
    json_response($result, $result['code']);
}
View::flash($result['ok'] ? 'ok' : 'error', $result['message']);
redirect($result['ok'] ? '/asset.php?id=' . $result['id'] : '/');
