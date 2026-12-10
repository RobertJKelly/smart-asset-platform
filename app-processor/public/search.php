<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, Config, RateLimiter, Security, View, WorkerClient, WorkerUnavailable};

$q = trim((string)($_GET['q'] ?? ''));
$results = null;
$notice = '';
$mode = '';

$renderList = static function (array $rows, string $empty): string {
    if (!$rows) {
        return '<p class="muted">' . e($empty) . '</p>';
    }
    $h = '<ul class="results">';
    foreach ($rows as $a) {
        $thumb = $a['media_kind'] === 'image'
            ? '<img src="/media.php?id=' . e($a['id']) . '" alt="" loading="lazy">'
            : '<span class="icon">' . View::kindIcon($a['media_kind']) . '</span>';
        $h .= '<li><a href="/asset.php?id=' . e($a['id']) . '">' . $thumb . '<div><b>' . e($a['title'] ?: $a['original_name']) . '</b>'
            . ($a['score'] !== null ? ' <span class="score">' . number_format((float)$a['score'], 3) . '</span>' : '')
            . '<div class="muted small">' . e($a['service_name']) . ' · ' . e($a['media_kind']) . '</div>'
            . '<div class="small">' . e(mb_strimwidth((string)$a['summary'], 0, 160, '…')) . '</div></div></a></li>';
    }
    return $h . '</ul>';
};

try {
    $isImageQuery = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($isImageQuery || $q !== '') {
        if ($isImageQuery) {
            Security::checkCsrf();
        }
        if (RateLimiter::overDailyCap('search', Config::int('GLOBAL_DAILY_SEARCH_CAP', 1000))) {
            throw new WorkerUnavailable('AI search has reached its daily limit for this public demo.');
        }
        $wait = RateLimiter::hit('search', Config::int('RATE_LIMIT_SEARCH', 30), Config::int('RATE_LIMIT_SEARCH_WINDOW', 300));
        if ($wait > 0) {
            header('Retry-After: ' . $wait);
            throw new WorkerUnavailable('Search limit reached - showing keyword results only.');
        }
    }

    if ($isImageQuery) {
        // Cross-modal: query IMAGE -> 1408-d vector -> nearest images, PDFs and audio.
        $f = $_FILES['image'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 10 * 1024 * 1024) {
            $notice = 'Choose a JPG, PNG or WebP image under 10 MB.';
        } else {
            $sniff = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!in_array($sniff, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $notice = 'Query image must be JPG, PNG or WebP.';
            } else {
                $vec = WorkerClient::embedQuery(['image_b64' => base64_encode((string)file_get_contents($f['tmp_name'])),
                                                 'name' => (string)$f['name']]);
                $results = Assets::vectorSearch(null, $vec['mm_embedding']);
                $mode = 'image';
            }
        }
    } elseif ($q !== '') {
        $vec = WorkerClient::embedQuery(['text' => mb_substr($q, 0, 500)]);
        $results = Assets::vectorSearch($vec['text_embedding'], $vec['mm_embedding']);
        $mode = 'text';
    }
} catch (WorkerUnavailable | RuntimeException $e) {
    error_log(json_encode(['severity' => 'WARNING', 'message' => 'search degraded: ' . $e->getMessage()]));
    $notice = ($e instanceof WorkerUnavailable ? $e->getMessage() : 'AI search is unavailable right now.')
        . ($q !== '' ? ' Showing keyword matches instead.' : '');
    $results = $q !== '' ? ['keyword' => Assets::keywordSearch($q)] : null;
    $mode = 'keyword';
}

$body = '<section class="grid2">
  <div class="card"><h2>Semantic text search</h2>
    <p class="muted">Your words are embedded with <code>text-embedding-005</code> (768-d) and matched by meaning,
    and with <code>multimodalembedding@001</code> (1408-d) to find <em>images</em> that match the text.</p>
    <form method="get" action="/search.php"><input type="search" name="q" value="' . e($q) . '" placeholder="e.g. squat with knees caving, frayed cable, hypertrophy program" required maxlength="500">
    <button class="btn primary">Search</button></form>
  </div>
  <div class="card"><h2>Search by image (cross-modal)</h2>
    <p class="muted">Upload a photo; its pixels are embedded into the shared 1408-d space and compared with every asset —
    images, PDFs and audio alike. The query image is not stored.</p>
    <form method="post" action="/search.php" enctype="multipart/form-data">' . Security::csrfField() . '
      <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp" required> <button class="btn primary">Find similar</button></form>
  </div>
</section>';

if ($notice) {
    $body .= '<div class="flash error">' . e($notice) . '</div>';
}
if ($results !== null) {
    if ($mode === 'keyword') {
        $body .= '<section class="card"><h2>Keyword matches</h2>' . $renderList($results['keyword'], 'No matches.') . '</section>';
    } else {
        $body .= '<section class="grid2">';
        if ($mode === 'text') {
            $body .= '<div class="card"><h2>Semantic matches <span class="muted small">768-d · HNSW cosine</span></h2>'
                . $renderList($results['semantic'], 'No processed assets yet.') . '</div>';
        }
        $body .= '<div class="card"><h2>Cross-modal matches <span class="muted small">1408-d · HNSW cosine</span></h2>'
            . $renderList($results['crossmodal'], 'No processed assets yet.')
            . '<p class="muted small">Image↔text similarity scores are naturally lower than text↔text scores; compare ranks, not raw numbers across columns.</p></div>'
            . '</section>';
    }
}

echo View::page('Search', $body, '/search.php');
