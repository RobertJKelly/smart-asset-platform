<?php
declare(strict_types=1);

/*
 * Smart Asset Platform - app-processor bootstrap.
 * Plain PHP, no framework, no third-party packages: Google APIs are called
 * over REST with tokens from the Cloud Run metadata server (or a local
 * service-account key when testing ENV_MODE=gcp on a laptop).
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require __DIR__ . '/helpers.php';

// Production-safe error handling: log details, never print them.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_exception_handler(static function (Throwable $e): void {
    error_log(json_encode([
        'severity' => 'ERROR',
        'message' => get_class($e) . ': ' . $e->getMessage(),
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]));
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo App\View::page('Error', '<div class="card"><h2>Something went wrong</h2>'
        . '<p class="muted">The error was logged. Please try again.</p>'
        . '<p><a class="btn" href="/">Back to dashboard</a></p></div>');
});

App\Security::sendHeaders();
