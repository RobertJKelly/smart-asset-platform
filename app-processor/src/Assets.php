<?php
declare(strict_types=1);

namespace App;

final class Assets
{
    public const STATUSES = ['uploading', 'queued', 'processing', 'retrying', 'completed', 'failed', 'unsupported'];
    public const TERMINAL = ['completed', 'failed', 'unsupported'];

    private const LIST_COLS = 'a.id, a.original_name, a.mime_type, a.media_kind, a.size_bytes, a.service_code,
        a.status, a.attempts, a.error_message, a.title, a.summary, a.tags, a.created_at, a.updated_at,
        a.processed_at, s.name AS service_name';

    public static function recent(int $limit = 50, ?string $status = null, ?string $service = null): array
    {
        $where = [];
        $p = [];
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $where[] = 'a.status = ?';
            $p[] = $status;
        }
        if ($service !== null && $service !== '') {
            $where[] = 'a.service_code = ?';
            $p[] = $service;
        }
        $sql = 'SELECT ' . self::LIST_COLS . ' FROM assets a JOIN service_catalog s ON s.code = a.service_code'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY a.created_at DESC LIMIT ' . max(1, min($limit, 200));
        return array_map([self::class, 'shape'], Db::all($sql, $p));
    }

    public static function find(string $id): ?array
    {
        if (!self::isUuid($id)) {
            return null;
        }
        $row = Db::one('SELECT ' . self::LIST_COLS . ', a.storage_uri, a.ai_result, a.ai_model, a.schema_version,
                               (a.text_embedding IS NOT NULL) AS has_text_vec, (a.mm_embedding IS NOT NULL) AS has_mm_vec
                          FROM assets a JOIN service_catalog s ON s.code = a.service_code WHERE a.id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row = self::shape($row);
        $row['ai_result'] = $row['ai_result'] ? json_decode($row['ai_result'], true) : null;
        return $row;
    }

    public static function events(string $id): array
    {
        return Db::all('SELECT status, detail, created_at FROM asset_events WHERE asset_id = ? ORDER BY created_at, id', [$id]);
    }

    public static function counts(): array
    {
        $out = array_fill_keys(self::STATUSES, 0);
        foreach (Db::all('SELECT status, count(*) AS n FROM assets GROUP BY status') as $r) {
            $out[$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    public static function services(): array
    {
        return Db::all("SELECT s.*, (SELECT count(*) FROM assets a WHERE a.service_code = s.code
                                       AND a.created_at >= date_trunc('month', now())
                                       AND a.status <> 'unsupported') AS used_this_month
                          FROM service_catalog s ORDER BY sort_order");
    }

    public static function requeue(string $id): bool
    {
        return Db::exec("UPDATE assets SET status='queued', attempts=0, error_message=NULL, next_attempt_at=NULL
                          WHERE id = ? AND status = 'failed'", [$id]) === 1;
    }

    /**
     * Vector search. Two independent ANN lookups, each served by its own HNSW index:
     *   semantic    : 768-d text-embedding-005 space
     *   cross-modal : 1408-d multimodal space shared by images and text
     */
    public static function vectorSearch(?array $textVec, ?array $mmVec, int $k = 10): array
    {
        $pdo = Db::pdo();
        $pdo->exec('SET hnsw.ef_search = 100');
        $res = ['semantic' => [], 'crossmodal' => []];
        if ($textVec) {
            $res['semantic'] = array_map([self::class, 'shape'], Db::all(
                'SELECT ' . self::LIST_COLS . ', 1 - (a.text_embedding <=> ?::vector(768)) AS score
                   FROM assets a JOIN service_catalog s ON s.code = a.service_code
                  WHERE a.status = \'completed\' AND a.text_embedding IS NOT NULL
                  ORDER BY a.text_embedding <=> ?::vector(768) LIMIT ' . $k,
                [vec_literal($textVec), vec_literal($textVec)]
            ));
        }
        if ($mmVec) {
            $res['crossmodal'] = array_map([self::class, 'shape'], Db::all(
                'SELECT ' . self::LIST_COLS . ', 1 - (a.mm_embedding <=> ?::vector(1408)) AS score
                   FROM assets a JOIN service_catalog s ON s.code = a.service_code
                  WHERE a.status = \'completed\' AND a.mm_embedding IS NOT NULL
                  ORDER BY a.mm_embedding <=> ?::vector(1408) LIMIT ' . $k,
                [vec_literal($mmVec), vec_literal($mmVec)]
            ));
        }
        return $res;
    }

    /** Graceful degradation when the AI service is down or rate limited. */
    public static function keywordSearch(string $q, int $k = 20): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        return array_map([self::class, 'shape'], Db::all(
            'SELECT ' . self::LIST_COLS . ', NULL::float AS score FROM assets a
               JOIN service_catalog s ON s.code = a.service_code
              WHERE a.status = \'completed\'
                AND (a.title ILIKE ? OR a.summary ILIKE ? OR a.original_name ILIKE ? OR ? = ANY(a.tags))
              ORDER BY a.created_at DESC LIMIT ' . $k,
            [$like, $like, $like, strtolower($q)]
        ));
    }

    public static function isUuid(string $s): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $s);
    }

    private static function shape(array $r): array
    {
        $r['tags'] = pg_array($r['tags'] ?? null);
        $r['size_bytes'] = (int)($r['size_bytes'] ?? 0);
        $r['attempts'] = (int)($r['attempts'] ?? 0);
        if (array_key_exists('score', $r) && $r['score'] !== null) {
            $r['score'] = round((float)$r['score'], 4);
        }
        return $r;
    }
}
