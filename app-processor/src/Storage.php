<?php
declare(strict_types=1);

namespace App;

/**
 * ENV_MODE switch for blob storage (Phase 2 decoupling):
 *   local -> shared Docker volume  file:///var/www/html/storage/uploads/<id>/<name>
 *   gcp   -> Cloud Storage         gs://<bucket>/uploads/<id>/<name>
 * In gcp mode the object write itself is the event: the bucket's
 * OBJECT_FINALIZE notification publishes to Pub/Sub, which wakes the worker.
 */
final class Storage
{
    public static function uriFor(string $assetId, string $safeName): string
    {
        if (Config::isGcp()) {
            return sprintf('gs://%s/uploads/%s/%s', Config::require('GCS_BUCKET'), $assetId, $safeName);
        }
        return sprintf('file://%s/%s/%s', Config::uploadsDir(), $assetId, $safeName);
    }

    /** Persist an uploaded temp file at $uri. */
    public static function put(string $tmpPath, string $uri, string $mime): void
    {
        $u = parse_url($uri);
        if ($u['scheme'] === 'file') {
            $dir = dirname($u['path']);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new \RuntimeException('could not create upload directory');
            }
            if (!move_uploaded_file($tmpPath, $u['path']) && !rename($tmpPath, $u['path'])) {
                throw new \RuntimeException('could not store uploaded file');
            }
            chmod($u['path'], 0640);
            return;
        }
        // gs://
        $bucket = $u['host'];
        $object = ltrim($u['path'], '/');
        $url = 'https://storage.googleapis.com/upload/storage/v1/b/' . rawurlencode($bucket)
            . '/o?uploadType=media&ifGenerationMatch=0&name=' . rawurlencode($object);
        $r = Http::request('POST', $url, [
            'Authorization: Bearer ' . GoogleAuth::accessToken(),
            'Content-Type: ' . $mime,
        ], (string)file_get_contents($tmpPath), 120);
        if ($r->status !== 200) {
            throw new \RuntimeException('GCS upload failed: HTTP ' . $r->status);
        }
    }

    /** Stream an object to the browser (used by media.php for previews). */
    public static function stream(string $uri, string $mime): void
    {
        $u = parse_url($uri);
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=300');
        header('X-Content-Type-Options: nosniff');
        if ($u['scheme'] === 'file') {
            $root = realpath(Config::uploadsDir());
            $path = realpath($u['path']);
            if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                http_response_code(404);
                return;
            }
            header('Content-Length: ' . filesize($path));
            readfile($path);
            return;
        }
        $url = 'https://storage.googleapis.com/storage/v1/b/' . rawurlencode($u['host']) . '/o/'
            . rawurlencode(ltrim($u['path'], '/')) . '?alt=media';
        $r = Http::get($url, ['Authorization: Bearer ' . GoogleAuth::accessToken()], 120);
        if ($r->status !== 200) {
            http_response_code(404);
            return;
        }
        header('Content-Length: ' . strlen($r->body));
        echo $r->body;
    }

    /** gcp: ask the worker to retry an asset by publishing a message to the topic. */
    public static function publishReprocess(string $assetId): void
    {
        if (!Config::isGcp()) {
            return; // local poller picks up 'queued' rows on its own
        }
        $topic = sprintf('projects/%s/topics/%s', Config::require('GCP_PROJECT'), Config::get('PUBSUB_TOPIC', 'asset-uploads'));
        $r = Http::postJson('https://pubsub.googleapis.com/v1/' . $topic . ':publish', [
            'messages' => [['data' => base64_encode('reprocess'), 'attributes' => ['asset_id' => $assetId]]],
        ], ['Authorization: Bearer ' . GoogleAuth::accessToken()]);
        if ($r->status !== 200) {
            throw new \RuntimeException('Pub/Sub publish failed: HTTP ' . $r->status);
        }
    }
}
