<?php
declare(strict_types=1);

namespace App;

/**
 * Calls the ai-worker's /v1/embed-query to vectorize a search query. This is
 * the only synchronous app->worker call and it is on the *read* path only;
 * uploads never wait on the worker. In the cloud the worker is private, so we
 * attach an OIDC identity token minted for this service's own IAM account.
 */
final class WorkerClient
{
    /** Start the worker (cold start runs DB migrations). */
    public static function wake(): void
    {
        $base = rtrim(Config::get('WORKER_URL', 'http://ai-worker:8080'), '/');
        $headers = Config::isGcp() ? ['Authorization: Bearer ' . GoogleAuth::idToken($base)] : [];
        Http::get($base . '/health', $headers, 60);
    }

    /** @return array{text_embedding: ?array, mm_embedding: ?array} */
    public static function embedQuery(array $payload): array
    {
        $base = rtrim(Config::get('WORKER_URL', 'http://ai-worker:8080'), '/');
        $headers = [];
        if (Config::isGcp()) {
            $headers[] = 'Authorization: Bearer ' . GoogleAuth::idToken($base);
        }
        $r = Http::postJson($base . '/v1/embed-query', $payload, $headers, 45);
        $data = json_decode($r->body, true) ?: [];
        if ($r->status === 429) {
            throw new WorkerUnavailable('AI search is rate limited right now');
        }
        if ($r->status >= 400) {
            throw new WorkerUnavailable($data['error'] ?? ('worker HTTP ' . $r->status), $r->status);
        }
        return ['text_embedding' => $data['text_embedding'] ?? null, 'mm_embedding' => $data['mm_embedding'] ?? null];
    }
}
