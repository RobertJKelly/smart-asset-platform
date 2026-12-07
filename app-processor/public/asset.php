<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, Security, View};

$a = Assets::find((string)($_GET['id'] ?? ''));
if ($a === null) {
    http_response_code(404);
    echo View::page('Not found', '<div class="card"><h2>Asset not found</h2><p><a href="/">Back</a></p></div>');
    exit;
}
$r = $a['ai_result'] ?? [];
$id = e($a['id']);

// ---------- preview
$preview = match ($a['media_kind']) {
    'image' => '<img class="preview" src="/media.php?id=' . $id . '" alt="' . e($a['original_name']) . '">',
    'audio' => '<audio controls preload="none" src="/media.php?id=' . $id . '"></audio>',
    default => '<a class="btn" href="/media.php?id=' . $id . '" target="_blank" rel="noopener">Open PDF</a>',
};
if ($a['status'] === 'unsupported') {
    $preview = '<p class="muted">Preview disabled for unsupported content.</p>';
}

// ---------- list helper
$ul = static fn(array $items): string => $items
    ? '<ul>' . implode('', array_map(static fn($i) => '<li>' . e((string)$i) . '</li>', $items)) . '</ul>'
    : '<p class="muted">None</p>';

// ---------- service-specific result panels (FitVault)
$panel = '';
if ($a['status'] === 'completed' && $r) {
    switch ($a['service_code']) {
        case 'form_check':
            $score = (int)($r['form_score'] ?? 0);
            $panel = '<div class="kpis"><div><span class="n">' . $score . '/10</span>form score</div>'
                . '<div><span class="n risk-' . e($r['injury_risk'] ?? '') . '">' . e($r['injury_risk'] ?? '-') . '</span>injury risk</div>'
                . '<div><span class="n small">' . e($r['exercise'] ?? '-') . '</span>exercise</div></div>'
                . (empty($r['is_exercise_photo']) ? '<p class="err">This photo does not appear to show an exercise.</p>' : '')
                . '<h3>Coaching cues</h3>' . $ul($r['coaching_cues'] ?? [])
                . '<h3>Visible issues</h3>' . $ul($r['visible_issues'] ?? [])
                . '<p class="muted small">Educational feedback only - not medical advice.</p>';
            break;
        case 'program_digest':
            $rows = '';
            foreach ($r['schedule'] ?? [] as $day) {
                foreach (($day['exercises'] ?? []) ?: [['name' => '-']] as $i => $ex) {
                    $rows .= '<tr><td>' . ($i === 0 ? '<b>' . e($day['day'] ?? '') . '</b><div class="muted small">' . e($day['focus'] ?? '') . '</div>' : '') . '</td>'
                        . '<td>' . e($ex['name'] ?? '') . '</td><td>' . e($ex['sets'] ?? '') . '</td><td>' . e($ex['reps'] ?? '') . '</td>'
                        . '<td class="muted small">' . e($ex['notes'] ?? '') . '</td></tr>';
                }
            }
            $panel = '<div class="kpis"><div><span class="n small">' . e($r['goal'] ?? '-') . '</span>goal</div>'
                . '<div><span class="n small">' . e($r['level'] ?? '-') . '</span>level</div>'
                . '<div><span class="n">' . (int)($r['days_per_week'] ?? 0) . '</span>days / week</div>'
                . '<div><span class="n">' . (int)($r['duration_weeks'] ?? 0) . '</span>weeks</div></div>'
                . (empty($r['is_training_program']) ? '<p class="err">This PDF does not look like a training program.</p>' : '')
                . '<table class="plan"><thead><tr><th>Day</th><th>Exercise</th><th>Sets</th><th>Reps</th><th>Notes</th></tr></thead><tbody>'
                . ($rows ?: '<tr><td colspan="5" class="muted">No schedule found</td></tr>') . '</tbody></table>';
            break;
        case 'equipment_audit':
            $t = $r['maintenance_ticket'] ?? [];
            $panel = '<div class="kpis"><div><span class="n small">' . e($r['equipment_type'] ?? '-') . '</span>equipment</div>'
                . '<div><span class="n small cond-' . e($r['condition'] ?? '') . '">' . e(str_replace('_', ' ', $r['condition'] ?? '-')) . '</span>condition</div>'
                . '<div><span class="n prio-' . e($t['priority'] ?? '') . '">' . e($t['priority'] ?? '-') . '</span>ticket priority</div></div>'
                . (empty($r['is_gym_equipment']) ? '<p class="err">This does not appear to be gym equipment.</p>' : '')
                . '<h3>Hazards</h3>' . $ul($r['hazards'] ?? [])
                . '<div class="ticket"><b>Maintenance ticket</b><p>' . e($t['summary'] ?? '') . '</p><p><b>Action:</b> ' . e($t['recommended_action'] ?? '') . '</p></div>';
            break;
        case 'coach_notes':
            $panel = '<h3>Client summary</h3><p>' . e($r['client_summary'] ?? '') . '</p>'
                . '<h3>Action items</h3>' . $ul($r['action_items'] ?? [])
                . '<h3>Next session focus</h3><p>' . e($r['next_session_focus'] ?? '') . '</p>'
                . '<details><summary>Transcript</summary><pre class="wrap-text">' . e($r['transcript'] ?? '') . '</pre></details>';
            break;
        default:
            $panel = match ($a['media_kind']) {
                'image' => '<h3>Objects</h3>' . $ul($r['objects'] ?? [])
                    . (($r['text_in_image'] ?? '') !== '' ? '<h3>Text in image</h3><p>' . e($r['text_in_image']) . '</p>' : ''),
                'document' => '<p><b>Type:</b> ' . e($r['document_type'] ?? '') . '</p><h3>Key points</h3>' . $ul($r['key_points'] ?? []),
                'audio' => '<p><b>Language:</b> ' . e($r['language'] ?? '') . ' · <b>Speakers:</b> ' . (int)($r['speaker_count'] ?? 0) . '</p>'
                    . '<details open><summary>Transcript</summary><pre class="wrap-text">' . e($r['transcript'] ?? '') . '</pre></details>',
                default => '',
            };
    }
}

// ---------- timeline
$timeline = '';
foreach (Assets::events($a['id']) as $ev) {
    $timeline .= '<li>' . View::badge($ev['status']) . ' <span class="muted small">' . e(date('M j g:i:s a', strtotime($ev['created_at']))) . '</span>'
        . ($ev['detail'] ? '<div class="small err">' . e($ev['detail']) . '</div>' : '') . '</li>';
}

$retry = $a['status'] === 'failed'
    ? '<form method="post" action="/reprocess.php">' . Security::csrfField() . '<input type="hidden" name="id" value="' . $id . '"><button class="btn">Reprocess</button></form>'
    : '';

$pending = !in_array($a['status'], Assets::TERMINAL, true);
$body = '<p><a href="/">← Dashboard</a></p>
<section class="grid2 detail"' . ($pending ? ' data-poll-asset="' . $id . '"' : '') . '>
  <div class="card">
    <h2>' . View::kindIcon($a['media_kind']) . ' ' . e($a['title'] ?: $a['original_name']) . '</h2>
    <p>' . View::badge($a['status']) . ' <span class="muted small">' . e($a['service_name']) . ' · ' . e($a['mime_type']) . ' · ' . human_bytes($a['size_bytes']) . ' · attempts: ' . $a['attempts'] . '</span></p>
    ' . ($a['error_message'] ? '<p class="err">' . e($a['error_message']) . '</p>' : '') . $retry . '
    <div class="preview-wrap">' . $preview . '</div>
    ' . ($a['summary'] ? '<h3>Summary</h3><p>' . e($a['summary']) . '</p>' : '') . '
    <div>' . View::tags($a['tags']) . '</div>
    ' . $panel . '
  </div>
  <div class="card">
    <h3>Lifecycle</h3><ol class="timeline">' . $timeline . '</ol>
    <h3>Vectors</h3>
    <p class="small">768-d text: ' . ($a['has_text_vec'] ? '✅' : '—') . ' &nbsp; 1408-d multimodal: ' . ($a['has_mm_vec'] ? '✅' : '—') . '</p>
    <p class="small muted">Model: ' . e($a['ai_model'] ?? '—') . ' · schema v' . e((string)($a['schema_version'] ?? '—')) . '</p>
    ' . ($r ? '<details><summary>Raw AI JSON</summary><pre>' . e(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre></details>' : '') . '
  </div>
</section>';

echo View::page($a['title'] ?: $a['original_name'], $body);
