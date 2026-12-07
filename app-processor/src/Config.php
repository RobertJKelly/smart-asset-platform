<?php
declare(strict_types=1);

namespace App;

/** All configuration comes from the environment (Secret Manager in the cloud, .env locally). */
final class Config
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : $v;
    }

    public static function require(string $key): string
    {
        $v = self::get($key);
        if ($v === null) {
            throw new \RuntimeException("Missing required environment variable $key");
        }
        return $v;
    }

    public static function envMode(): string
    {
        $m = strtolower(self::get('ENV_MODE', 'local'));
        return in_array($m, ['local', 'gcp'], true) ? $m : 'local';
    }

    public static function isGcp(): bool
    {
        return self::envMode() === 'gcp';
    }

    public static function int(string $key, int $default): int
    {
        return (int)self::get($key, (string)$default);
    }

    public static function uploadsDir(): string
    {
        return rtrim(self::get('UPLOADS_DIR', '/var/www/html/storage/uploads'), '/');
    }

    public static function maxBytes(): int
    {
        return self::int('MAX_UPLOAD_BYTES', 20 * 1024 * 1024);
    }
}
