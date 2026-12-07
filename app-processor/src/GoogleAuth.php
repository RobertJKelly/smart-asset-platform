<?php
declare(strict_types=1);

namespace App;

/**
 * Minimal Google credential helper (no SDK dependency).
 *
 *  - On Cloud Run: tokens come from the metadata server for the service's
 *    own IAM service account. No key files exist anywhere.
 *  - Local ENV_MODE=gcp testing: GOOGLE_APPLICATION_CREDENTIALS may point
 *    at a service-account key; we sign a JWT (RS256) and exchange it.
 */
final class GoogleAuth
{
    private const META = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/';
    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';
    private static array $cache = [];

    /** OAuth2 access token for Google APIs (GCS, Pub/Sub). */
    public static function accessToken(): string
    {
        return self::cached('access', static function (): array {
            $key = self::keyFile();
            if ($key !== null) {
                $resp = self::exchange($key, ['scope' => self::SCOPE]);
                return [$resp['access_token'], time() + (int)($resp['expires_in'] ?? 3600)];
            }
            $resp = json_decode(Http::get(self::META . 'token', ['Metadata-Flavor: Google'])->body, true);
            return [$resp['access_token'], time() + (int)$resp['expires_in']];
        });
    }

    /** OIDC identity token whose audience is another Cloud Run service (the ai-worker). */
    public static function idToken(string $audience): string
    {
        return self::cached('id:' . $audience, static function () use ($audience): array {
            $key = self::keyFile();
            if ($key !== null) {
                $resp = self::exchange($key, ['target_audience' => $audience]);
                return [$resp['id_token'], time() + 3000];
            }
            $tok = Http::get(self::META . 'identity?audience=' . rawurlencode($audience), ['Metadata-Flavor: Google'])->body;
            return [trim($tok), time() + 3000];
        });
    }

    private static function cached(string $k, callable $fetch): string
    {
        if (isset(self::$cache[$k]) && self::$cache[$k][1] > time() + 60) {
            return self::$cache[$k][0];
        }
        self::$cache[$k] = $fetch();
        return self::$cache[$k][0];
    }

    private static function keyFile(): ?array
    {
        $path = Config::get('GOOGLE_APPLICATION_CREDENTIALS');
        if ($path === null || !is_readable($path)) {
            return null;
        }
        $key = json_decode((string)file_get_contents($path), true);
        return (is_array($key) && ($key['type'] ?? '') === 'service_account') ? $key : null;
    }

    /** Self-signed JWT -> token endpoint (RFC 7523). */
    public static function signJwt(array $key, array $extraClaims, ?int $now = null): string
    {
        $now ??= time();
        $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $key['private_key_id'] ?? '']));
        $claims = $b64(json_encode(array_merge([
            'iss' => $key['client_email'],
            'aud' => $key['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ], $extraClaims)));
        $sig = '';
        if (!openssl_sign("$header.$claims", $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('JWT signing failed');
        }
        return "$header.$claims." . $b64($sig);
    }

    private static function exchange(array $key, array $claims): array
    {
        $jwt = self::signJwt($key, $claims);
        $r = Http::postForm($key['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        if ($r->status !== 200) {
            throw new \RuntimeException('token exchange failed: HTTP ' . $r->status);
        }
        return json_decode($r->body, true);
    }
}
