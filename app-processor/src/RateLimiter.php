<?php
declare(strict_types=1);

namespace App;

/** Sliding-window limiter stored in Postgres, so it holds across Cloud Run instances. */
final class RateLimiter
{
    /**
     * Global circuit breaker for spend: caps AI-backed actions per UTC day
     * across ALL clients, so rotating IPs cannot exhaust the Vertex AI budget.
     * Counts this bucket's events since midnight UTC (rate_events keeps 1 day).
     */
    public static function overDailyCap(string $bucket, int $cap): bool
    {
        if ($cap <= 0) {
            return false;
        }
        $n = (int)Db::one(
            "SELECT count(*) AS n FROM rate_events WHERE bucket = ? AND created_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'",
            [$bucket]
        )['n'];
        if ($n >= $cap) {
            error_log(json_encode(['severity' => 'WARNING', 'message' => "global daily cap reached for $bucket ($n/$cap)"]));
            return true;
        }
        return false;
    }

    /**
     * @return int seconds to wait (0 = allowed). Records the hit when allowed.
     */
    public static function hit(string $bucket, int $limit, int $windowSeconds): int
    {
        $key = Security::clientHash();
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // Serialize concurrent hits for the same client+bucket.
            Db::exec('SELECT pg_advisory_xact_lock(hashtext(?))', [$bucket . ':' . $key]);
            $row = Db::one(
                "SELECT count(*) AS n, min(created_at) AS oldest FROM rate_events
                  WHERE bucket = ? AND key_hash = ? AND created_at > now() - make_interval(secs => ?)",
                [$bucket, $key, $windowSeconds]
            );
            if ((int)$row['n'] >= $limit) {
                $pdo->commit();
                $retry = $windowSeconds - (time() - strtotime((string)$row['oldest']));
                return max(1, $retry);
            }
            Db::exec('INSERT INTO rate_events (bucket, key_hash) VALUES (?, ?)', [$bucket, $key]);
            // Opportunistic cleanup keeps the table tiny.
            if (random_int(1, 50) === 1) {
                Db::exec("DELETE FROM rate_events WHERE created_at < now() - interval '1 day'");
            }
            $pdo->commit();
            return 0;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
