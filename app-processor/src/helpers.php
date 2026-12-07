<?php
declare(strict_types=1);

/** HTML-escape for output. */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_response(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect(string $to, int $code = 303): never
{
    header('Location: ' . $to, true, $code);
    exit;
}

function human_bytes(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $v = (float)$b;
    while ($v >= 1024 && $i < count($u) - 1) {
        $v /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)$b : number_format($v, 1)) . ' ' . $u[$i];
}

function money(int $cents): string
{
    return $cents === 0 ? 'Free' : '$' . number_format($cents / 100, 2);
}

/** Postgres text[] literal -> PHP array */
function pg_array(?string $lit): array
{
    if ($lit === null || $lit === '{}' || $lit === '') {
        return [];
    }
    $inner = substr($lit, 1, -1);
    $out = str_getcsv($inner, ',', '"', '\\');
    return array_values(array_filter(array_map('strval', $out), static fn($v) => $v !== ''));
}

/** PHP array -> Postgres text[] literal (values are quoted and escaped) */
function to_pg_array(array $vals): string
{
    $q = array_map(static fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"', $vals);
    return '{' . implode(',', $q) . '}';
}

/** pgvector literal from a float list */
function vec_literal(array $v): string
{
    return '[' . implode(',', array_map(static fn($x) => sprintf('%.7g', (float)$x), $v)) . ']';
}
