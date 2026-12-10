<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            // DB_HOST is a hostname locally (postgres-db) or the Cloud SQL
            // unix-socket directory on Cloud Run (/cloudsql/PROJECT:REGION:INSTANCE).
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                Config::get('DB_HOST', 'postgres-db'),
                Config::get('DB_PORT', '5432'),
                Config::get('DB_NAME', 'assets')
            );
            self::$pdo = new PDO($dsn, Config::get('DB_USER', 'assets'), Config::require('DB_PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            self::ensureSchema(self::$pdo);
        }
        return self::$pdo;
    }

    /**
     * The ai-worker owns migrations (it applies db/init.sql on boot). On Cloud
     * Run it scales to zero, so on a fresh deploy the tables may not exist
     * yet: wake the worker and wait briefly instead of failing the request.
     */
    private static function ensureSchema(PDO $pdo): void
    {
        $ready = static fn(): bool => (bool)$pdo->query("SELECT to_regclass('public.assets') IS NOT NULL")->fetchColumn();
        if ($ready()) {
            return;
        }
        error_log(json_encode(['severity' => 'WARNING', 'message' => 'schema missing; waking ai-worker to run migrations']));
        for ($i = 0; $i < 4; $i++) {
            try {
                WorkerClient::wake();
            } catch (\Throwable $e) {
                error_log(json_encode(['severity' => 'WARNING', 'message' => 'wake failed: ' . $e->getMessage()]));
            }
            if ($ready()) {
                return;
            }
            sleep(3);
        }
        throw new \RuntimeException('Database schema is not initialized yet (ai-worker has not migrated).');
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function exec(string $sql, array $params = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }
}
