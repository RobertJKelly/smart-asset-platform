<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use App\{Assets, View};

/*
 * EXTRA CREDIT - FitVault: commercial service offerings built on the Smart
 * Asset pipeline, themed for gyms and personal trainers. Each service is a
 * row in service_catalog with its own accepted media, Gemini prompt, JSON
 * schema, pricing tier and a metered monthly allowance.
 */
$services = Assets::services();
$cards = '';
$totalCents = 0;
foreach ($services as $s) {
    $used = (int)$s['used_this_month'];
    $incl = (int)$s['included_units'];
    $over = max(0, $used - $incl);
    $bill = (int)$s['price_cents_month'] + $over * (int)$s['overage_cents'];
    $totalCents += $bill;
    $pct = $incl > 0 ? min(100, (int)round($used * 100 / $incl)) : 0;
    $cards .= '<div class="card svc tier-' . e($s['tier']) . '">'
        . '<div class="svc-head"><span class="tier">' . e($s['tier']) . '</span><span class="price">' . money((int)$s['price_cents_month'])
        . ($s['price_cents_month'] > 0 ? '<small>/mo</small>' : '') . '</span></div>'
        . '<h2>' . e($s['name']) . '</h2><p class="tagline">' . e($s['tagline']) . '</p>'
        . '<p class="small">' . e($s['description']) . '</p>'
        . '<p class="small muted">Accepts: ' . e(implode(', ', pg_array($s['accepted_kinds']))) . ' · '
        . $incl . ' included / mo · ' . money((int)$s['overage_cents']) . ' each after</p>'
        . '<div class="meter" title="' . $used . ' of ' . $incl . '"><div class="fill" data-pct="' . $pct . '"></div></div>'
        . '<p class="small">' . $used . ' / ' . $incl . ' used this month' . ($over ? ' · <b>' . $over . ' overage</b>' : '') . '</p>'
        . '<a class="btn primary" href="/?use=' . e($s['code']) . '">Try ' . e($s['name']) . '</a></div>';
}

$body = '<section class="hero card">
  <h1>FitVault <span class="muted">— AI media services for gyms &amp; coaches</span></h1>
  <p>FitVault packages the Smart Asset pipeline into products a gym can buy: members get form feedback, coaches turn
  PDFs and voice memos into structured plans, and front-desk staff turn a phone photo of a broken machine into a
  prioritized maintenance ticket. Every service runs on the same event-driven backbone (GCS → Pub/Sub → Cloud Run →
  Vertex AI → Cloud SQL), so adding a product is a catalog row, a prompt and a JSON schema — not a new system.</p>
  <p class="small muted">Estimated bill this month (all services, demo tenant): <b>' . money($totalCents) . '</b></p>
</section>
<section class="svc-grid">' . $cards . '</section>
<section class="card"><h2>Why this is commercially viable</h2><ul>
  <li><b>Clear buyer:</b> independent gyms and personal trainers already pay for member apps, programming software and maintenance logs; FitVault plugs into those workflows.</li>
  <li><b>Usage-based margin:</b> each asset costs cents in Gemini/embedding calls; tiers price per asset with an included allowance plus overage, metered from the same database.</li>
  <li><b>Defensible data:</b> every processed asset is vector-indexed, so a gym builds a searchable library ("show me every P1 hazard on cable machines") that improves with use.</li>
  <li><b>Safety by design:</b> structured outputs are schema-validated, form feedback is framed as educational, raw IPs are never stored, and per-client rate limits cap abuse and spend.</li>
  <li><b>Roadmap:</b> multi-tenant accounts and Stripe billing, short-video form checks, member-facing mobile upload, Looker Studio reports on equipment downtime.</li>
</ul></section>';

echo View::page('FitVault Services', $body, '/services.php');
