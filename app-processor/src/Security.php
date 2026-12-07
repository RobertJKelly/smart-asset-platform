<?php
declare(strict_types=1);

namespace App;

final class Security
{
    public static function sendHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; "
            . "style-src 'self'; script-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Frame-Options: DENY');
        if (Config::isGcp()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    private static function secret(): string
    {
        // APP_SECRET comes from Secret Manager in the cloud and .env locally.
        return Config::require('APP_SECRET');
    }

    /**
     * Stateless CSRF (signed double-submit cookie). Works across Cloud Run
     * instances because nothing is stored server-side.
     */
    public static function csrfToken(): string
    {
        static $token = null;
        if ($token !== null) {
            return $token;
        }
        $cookie = $_COOKIE['csrf'] ?? '';
        if (!self::validCsrfValue($cookie)) {
            $nonce = bin2hex(random_bytes(16));
            $cookie = $nonce . '.' . hash_hmac('sha256', $nonce, self::secret());
            setcookie('csrf', $cookie, [
                'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => Config::isGcp(),
            ]);
            $_COOKIE['csrf'] = $cookie;
        }
        return $token = $cookie;
    }

    private static function validCsrfValue(string $v): bool
    {
        $parts = explode('.', $v);
        return count($parts) === 2
            && hash_equals(hash_hmac('sha256', $parts[0], self::secret()), $parts[1]);
    }

    public static function checkCsrf(): void
    {
        $sent = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $cookie = (string)($_COOKIE['csrf'] ?? '');
        if ($cookie === '' || !hash_equals($cookie, $sent) || !self::validCsrfValue($cookie)) {
            http_response_code(403);
            echo View::page('Forbidden', '<div class="card"><h2>Session expired</h2><p>Please reload the page and try again.</p></div>');
            exit;
        }
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . e(self::csrfToken()) . '">';
    }

    /**
     * Client IP behind Cloud Run's front end. Google appends the real client
     * address to X-Forwarded-For, so we trust only the right-most hop(s).
     */
    public static function clientIp(): string
    {
        $hops = Config::int('TRUSTED_PROXY_HOPS', Config::isGcp() ? 1 : 0);
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($hops > 0 && $xff !== '') {
            $list = array_map('trim', explode(',', $xff));
            $ip = $list[max(0, count($list) - $hops)] ?? '';
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** We never store raw IPs - only a keyed hash, enough for rate limiting. */
    public static function clientHash(): string
    {
        return substr(hash_hmac('sha256', self::clientIp(), self::secret()), 0, 32);
    }
}
