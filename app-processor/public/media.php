<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, Db, Storage};

$id = (string)($_GET['id'] ?? '');
if (!Assets::isUuid($id)) {
    http_response_code(404);
    exit;
}
$row = Db::one("SELECT storage_uri, mime_type, original_name FROM assets WHERE id = ? AND status <> 'unsupported'", [$id]);
if ($row === null) {
    http_response_code(404);
    exit;
}
// Only ever serve with the validated canonical MIME type; PDFs/audio as
// inline but sandboxed so nothing in a file can script our origin.
// (Chrome's built-in PDF viewer refuses sandboxed responses, so PDFs - whose
// type was verified by magic bytes on upload and again by the worker - skip it.)
header($row['mime_type'] === 'application/pdf'
    ? "Content-Security-Policy: default-src 'none'; object-src 'self'; frame-ancestors 'self'"
    : "Content-Security-Policy: sandbox; default-src 'none'; img-src 'self'; media-src 'self'");
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $row['original_name']) . '"');
Storage::stream($row['storage_uri'], $row['mime_type']);
