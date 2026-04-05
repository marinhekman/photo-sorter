<?php

/**
 * Router script for PHP's built-in web server.
 *
 * When running normally: serves existing static files directly.
 * When running as a phar: reads static files from inside the phar and serves them.
 */

$requestUri  = $_SERVER['REQUEST_URI'];
$requestPath = parse_url($requestUri, PHP_URL_PATH);

// Detect if we're running inside a phar
$pharRunning = Phar::running(false);

if ($pharRunning) {
    // Serve static files from inside the phar
    $staticPath = 'phar://' . $pharRunning . '/public' . $requestPath;

    if ($requestPath !== '/' && file_exists($staticPath) && !is_dir($staticPath)) {
        $mime = getMimeType($requestPath);
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=86400');
        readfile($staticPath);
        return;
    }
} else {
    // Normal filesystem — let the built-in server handle static files natively
    $staticFile = __DIR__ . $requestPath;
    if ($requestPath !== '/' && file_exists($staticFile) && !is_dir($staticFile)) {
        return false;
    }
}

// Everything else goes through Symfony
require __DIR__ . '/index.php';

// ── Helpers ───────────────────────────────────────────────────────────────────

function getMimeType(string $path): string
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return match($ext) {
        'js'    => 'application/javascript',
        'css'   => 'text/css',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'eot'   => 'application/vnd.ms-fontobject',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'ico'   => 'image/x-icon',
        'map'   => 'application/json',
        default => 'application/octet-stream',
    };
}
