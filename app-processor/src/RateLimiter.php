<?php
declare(strict_types=1);

namespace App;

/** Sliding-window limiter stored in Postgres, so it holds across Cloud Run instances. */
final class RateLimiter
{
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
