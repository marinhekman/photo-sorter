<?php

// No execution time limit — scanning large directories can take a while.
set_time_limit(0);

use App\Kernel;

// When running as a phar, vendor/ lives inside the phar.
// PHAR_PATH is set by the phar stub and passed through via environment.
$pharPath  = getenv('PHAR_PATH');
$vendorDir = $pharPath
    ? 'phar://' . str_replace('\\', '/', $pharPath) . '/vendor'
    : dirname(__DIR__) . '/vendor';

require_once $vendorDir . '/autoload_runtime.php';

return function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
