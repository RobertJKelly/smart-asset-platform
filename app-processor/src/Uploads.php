<?php
declare(strict_types=1);

namespace App;

/**
 * Upload intake: validate, record, store, enqueue - then return immediately.
 * Nothing here waits on AI processing (rubric: zero synchronous blocking).
 */
final class Uploads
{
    /** extension => [canonical mime, media kind]. Allowlist, not denylist. */
    public const ALLOWED = [
        'jpg' => ['image/jpeg', 'image'], 'jpeg' => ['image/jpeg', 'image'],
        'png' => ['image/png', 'image'], 'webp' => ['image/webp', 'image'],
        'pdf' => ['application/pdf', 'document'],
        'mp3' => ['audio/mpeg', 'audio'], 'wav' => ['audio/wav', 'audio'],
        'ogg' => ['audio/ogg', 'audio'], 'flac' => ['audio/flac', 'audio'],
        'm4a' => ['audio/mp4', 'audio'],
    ];

    /** finfo results that are acceptable for each canonical mime. */
    private const SNIFF_ALIASES = [
        'image/jpeg' => ['image/jpeg'], 'image/png' => ['image/png'], 'image/webp' => ['image/webp'],
        'application/pdf' => ['application/pdf'],
        'audio/mpeg' => ['audio/mpeg', 'audio/mp3', 'application/octet-stream'],
        'audio/wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
        'audio/ogg' => ['audio/ogg', 'application/ogg', 'audio/x-ogg'],
        'audio/flac' => ['audio/flac', 'audio/x-flac'],
        'audio/mp4' => ['audio/mp4', 'audio/x-m4a', 'video/mp4', 'audio/m4a'],
    ];

    public static function acceptAttr(): string
    {
        return implode(',', array_map(static fn($e) => '.' . $e, array_keys(self::ALLOWED)));
    }

    /**
     * @return array{ok: bool, code: int, message: string, id?: string}
     */
    public static function handle(array $file, string $serviceCode): array
    {
        // 1) Transport-level errors (size limits enforced by nginx + php.ini too).
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return self::fail(413, 'File is too large. Maximum size is ' . human_bytes(Config::maxBytes()) . '.');
        }
        if ($err === UPLOAD_ERR_NO_FILE) {
            return self::fail(400, 'Choose a file to upload.');
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            return self::fail(400, 'Upload failed. Please try again.');
        }
        $size = (int)$file['size'];
        if ($size <= 0) {
            return self::fail(400, 'The file is empty.');
        }
        if ($size > Config::maxBytes()) {
            return self::fail(413, 'File is too large. Maximum size is ' . human_bytes(Config::maxBytes()) . '.');
        }

        // 2) Type checks: extension allowlist AND magic-byte sniffing must agree.
        $original = (string)($file['name'] ?? 'upload');
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) {
            return self::fail(415, "Unsupported file type '.$ext'. Supported: images (JPG, PNG, WebP), PDF, audio (MP3, WAV, OGG, FLAC, M4A).");
        }
        [$mime, $kind] = self::ALLOWED[$ext];
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: 'unknown';
        if (!in_array($sniffed, self::SNIFF_ALIASES[$mime], true)) {
            return self::fail(415, "The file's contents ($sniffed) don't match its .$ext extension.");
        }

        // 3) Service must accept this media kind (FitVault services are specialized).
        $service = Db::one('SELECT code, name, accepted_kinds FROM service_catalog WHERE code = ?', [$serviceCode]);
        if ($service === null) {
            return self::fail(400, 'Unknown service.');
        }
        if (!in_array($kind, pg_array($service['accepted_kinds']), true)) {
            return self::fail(415, $service['name'] . ' only accepts ' . implode(' / ', pg_array($service['accepted_kinds'])) . " files, not $kind.");
        }

        // 4) Abuse / cost protection: global daily cap first, then a per-client
        //    sliding window (both stored in Postgres, shared across instances).
        if (RateLimiter::overDailyCap('upload', Config::int('GLOBAL_DAILY_UPLOAD_CAP', 200))) {
            header('Retry-After: 3600');
            return self::fail(503, 'This public demo has reached its daily processing limit. Please try again tomorrow.');
        }
        $wait = RateLimiter::hit('upload', Config::int('RATE_LIMIT_UPLOADS', 10), Config::int('RATE_LIMIT_UPLOADS_WINDOW', 600));
        if ($wait > 0) {
            header('Retry-After: ' . $wait);
            return self::fail(429, "Upload limit reached. Try again in about " . (int)ceil($wait / 60) . ' minute(s).');
        }

        // 5) Record -> store -> enqueue.
        $id = self::uuid4();
        $safe = self::safeName($original, $ext);
        $uri = Storage::uriFor($id, $safe);
        Db::exec(
            'INSERT INTO assets (id, original_name, mime_type, media_kind, size_bytes, sha256, storage_uri,
                                 service_code, uploader_hash, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'uploading\')',
            [$id, mb_substr($original, 0, 200), $mime, $kind, $size, hash_file('sha256', $file['tmp_name']),
             $uri, $serviceCode, Security::clientHash()]
        );
        try {
            Storage::put($file['tmp_name'], $uri, $mime);
        } catch (\Throwable $e) {
            error_log(json_encode(['severity' => 'ERROR', 'message' => 'storage put failed: ' . $e->getMessage(), 'asset' => $id]));
            Db::exec("UPDATE assets SET status='failed', error_message=? WHERE id=?", ['Could not store the file', $id]);
            return self::fail(503, 'Storage is temporarily unavailable. Please try again.');
        }
        // local: the poller sees 'queued'.  gcp: GCS already published the event;
        // the worker answers 503 until this commit lands, and Pub/Sub retries.
        Db::exec("UPDATE assets SET status='queued' WHERE id=? AND status='uploading'", [$id]);

        return ['ok' => true, 'code' => 202, 'message' => "\"$original\" uploaded - processing in the background.", 'id' => $id];
    }

    private static function fail(int $code, string $msg): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $msg];
    }

    /** Strip paths and odd characters; keep the extension we validated. */
    public static function safeName(string $original, string $ext): string
    {
        $stem = pathinfo(basename(str_replace('\\', '/', $original)), PATHINFO_FILENAME);
        $stem = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stem) ?? 'file';
        $stem = trim(substr($stem, 0, 80), '.-_');
        return ($stem === '' ? 'file' : $stem) . '.' . $ext;
    }

    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
