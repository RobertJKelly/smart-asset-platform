<?php
declare(strict_types=1);

namespace App;

final class View
{
    public static function page(string $title, string $body, string $active = ''): string
    {
        $nav = '';
        foreach (['/' => 'Dashboard', '/search.php' => 'Search', '/services.php' => 'FitVault Services'] as $href => $label) {
            $cls = $active === $href ? ' class="active"' : '';
            $nav .= "<a href=\"$href\"$cls>" . e($label) . '</a>';
        }
        $mode = Config::isGcp() ? 'Cloud Run · GCS · Pub/Sub · Vertex AI' : 'local · docker compose';
        $flash = self::takeFlash();
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . e($title) . ' · Smart Asset Platform</title>'
            . '<link rel="stylesheet" href="/static/app.css"><script src="/static/app.js" defer></script>'
            . '</head><body><header class="top"><div class="wrap">'
            . '<a class="brand" href="/"><span class="logo">◆</span> Smart Asset <em>× FitVault</em></a>'
            . "<nav>$nav</nav><span class=\"mode\">" . e($mode) . '</span></div></header>'
            . '<main class="wrap"><div class="demo-banner">Public demo. Anyone with this link can see every upload, so please do not upload personal or sensitive files.</div>'
            . $flash . $body . '</main>'
            . '<footer class="wrap muted">CIS 3100 Final Project · Multimodal Smart Asset Management Platform</footer>'
            . '</body></html>';
    }

    public static function badge(string $status): string
    {
        return '<span class="badge s-' . e($status) . '">' . e($status) . '</span>';
    }

    public static function kindIcon(string $kind): string
    {
        return ['image' => '🖼️', 'document' => '📄', 'audio' => '🎧'][$kind] ?? '📦';
    }

    public static function tags(array $tags): string
    {
        return implode('', array_map(static fn($t) => '<span class="tag">' . e($t) . '</span>', $tags));
    }

    /** Flash messages survive the POST->redirect via a short-lived cookie. */
    public static function flash(string $type, string $msg): void
    {
        setcookie('flash', base64_encode(json_encode([$type, $msg])), [
            'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => Config::isGcp(), 'expires' => time() + 60,
        ]);
    }

    private static function takeFlash(): string
    {
        if (empty($_COOKIE['flash'])) {
            return '';
        }
        $data = json_decode((string)base64_decode((string)$_COOKIE['flash'], true), true);
        setcookie('flash', '', ['path' => '/', 'expires' => 1]);
        if (!is_array($data) || count($data) !== 2) {
            return '';
        }
        $type = in_array($data[0], ['ok', 'error'], true) ? $data[0] : 'ok';
        return '<div class="flash ' . $type . '">' . e((string)$data[1]) . '</div>';
    }

    public static function assetRows(array $assets): string
    {
        if (!$assets) {
            return '<tr><td colspan="6" class="muted center">No assets yet - upload something above.</td></tr>';
        }
        $html = '';
        foreach ($assets as $a) {
            $html .= '<tr data-id="' . e($a['id']) . '" data-status="' . e($a['status']) . '">'
                . '<td>' . self::kindIcon($a['media_kind']) . '</td>'
                . '<td><a href="/asset.php?id=' . e($a['id']) . '">' . e($a['title'] ?: $a['original_name']) . '</a>'
                . '<div class="muted small">' . e($a['original_name']) . ' · ' . human_bytes($a['size_bytes']) . '</div></td>'
                . '<td>' . e($a['service_name']) . '</td>'
                . '<td>' . self::badge($a['status'])
                . ($a['status'] === 'retrying' || $a['attempts'] > 1 ? '<div class="muted small">attempt ' . $a['attempts'] . '</div>' : '')
                . ($a['error_message'] && $a['status'] !== 'completed' ? '<div class="err small">' . e(mb_strimwidth($a['error_message'], 0, 90, '…')) . '</div>' : '')
                . '</td>'
                . '<td class="tags-cell">' . self::tags(array_slice($a['tags'], 0, 5)) . '</td>'
                . '<td class="muted small">' . e(date('M j, g:i:s a', strtotime($a['created_at']))) . '</td></tr>';
        }
        return $html;
    }
}
