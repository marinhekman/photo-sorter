<?php

// No execution time limit — scanning large directories can take a while.
set_time_limit(0);

use App\Kernel;

// When running as a phar, vendor/ lives inside the phar, not next to public/
$pharRunning = Phar::running(false);
$vendorDir   = $pharRunning
    ? 'phar://' . str_replace('\\', '/', $pharRunning) . '/vendor'
    : dirname(__DIR__) . '/vendor';

require_once $vendorDir . '/autoload_runtime.php';

return function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
