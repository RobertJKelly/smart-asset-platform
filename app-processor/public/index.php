<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, Security, Uploads, View};

$status = $_GET['status'] ?? null;
$serviceFilter = $_GET['service'] ?? null;
$preselect = (string)($_GET['use'] ?? 'general');
$counts = Assets::counts();
$services = Assets::services();
$assets = Assets::recent(50, $status, $serviceFilter);

$opts = '';
foreach ($services as $s) {
    $sel = $s['code'] === $preselect ? ' selected' : '';
    $opts .= '<option value="' . e($s['code']) . '"' . $sel . ' data-kinds="' . e(implode(',', pg_array($s['accepted_kinds']))) . '">'
        . e($s['name']) . ' — ' . e(implode(', ', pg_array($s['accepted_kinds']))) . '</option>';
}

$cards = '';
foreach (['queued', 'processing', 'retrying', 'completed', 'failed', 'unsupported'] as $st) {
    $active = $status === $st ? ' active' : '';
    $cards .= '<a class="stat' . $active . '" href="/?status=' . $st . '"><span class="n" data-count="' . $st . '">'
        . ($counts[$st] + ($st === 'queued' ? $counts['uploading'] : 0)) . '</span>' . View::badge($st) . '</a>';
}

$body = '
<section class="grid2">
  <div class="card">
    <h2>Upload media</h2>
    <p class="muted">Images are visually tagged, PDFs summarized and audio transcribed by Gemini on Vertex AI.
    The upload returns instantly; processing happens asynchronously.</p>
    <form id="upload-form" method="post" action="/upload.php" enctype="multipart/form-data">
      ' . Security::csrfField() . '
      <label>Service<select name="service" id="service">' . $opts . '</select></label>
      <label class="drop">
        <input type="file" name="file" id="file" required accept="' . e(Uploads::acceptAttr()) . '">
        <span>Drop a file or click to choose · max ' . human_bytes(App\Config::maxBytes()) . '</span>
      </label>
      <button class="btn primary" type="submit">Upload</button>
      <div id="upload-msg" class="small" role="status"></div>
    </form>
  </div>
  <div class="card">
    <h2>Pipeline status</h2>
    <div class="stats">' . $cards . '</div>
    <p class="muted small">uploading → queued → processing → completed &nbsp;|&nbsp; transient errors and 429s go to
    <b>retrying</b> with exponential backoff; spoofed or unreadable files end as <b>unsupported</b>.</p>
    ' . ($status || $serviceFilter ? '<p><a href="/">Clear filter</a></p>' : '') . '
  </div>
</section>
<section class="card">
  <h2>Assets <span class="muted small" id="live">auto-refreshing</span></h2>
  <table class="assets"><thead><tr><th></th><th>Asset</th><th>Service</th><th>State</th><th>Tags</th><th>Uploaded</th></tr></thead>
  <tbody id="asset-rows" data-status="' . e((string)$status) . '" data-service="' . e((string)$serviceFilter) . '">'
    . View::assetRows($assets) . '</tbody></table>
</section>';

echo View::page('Dashboard', $body, '/');
