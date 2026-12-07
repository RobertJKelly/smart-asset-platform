<?php
declare(strict_types=1);

namespace App;

/** Tiny cURL wrapper with sane timeouts. */
final class Http
{
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): HttpResponse
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("HTTP $method failed: $err");
        }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new HttpResponse($code, (string)$out);
    }

    public static function get(string $url, array $headers = [], int $timeout = 30): HttpResponse
    {
        return self::request('GET', $url, $headers, null, $timeout);
    }

    public static function postJson(string $url, array $data, array $headers = [], int $timeout = 30): HttpResponse
    {
        return self::request('POST', $url, array_merge(['Content-Type: application/json'], $headers),
            json_encode($data, JSON_UNESCAPED_SLASHES), $timeout);
    }

    public static function postForm(string $url, array $fields): HttpResponse
    {
        return self::request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields));
    }
}
