<?php

/**
 * Router script for PHP's built-in web server.
 * Serves static files directly; routes everything else through index.php.
 */

$requestUri  = $_SERVER['REQUEST_URI'];
$requestPath = parse_url($requestUri, PHP_URL_PATH);
$staticFile  = __DIR__ . $requestPath;

// Serve existing static files (js, css, images, etc.) directly
if ($requestPath !== '/' && file_exists($staticFile) && !is_dir($staticFile)) {
    return false; // let the built-in server handle it natively
}

// Everything else goes through Symfony
require __DIR__ . '/index.php';
