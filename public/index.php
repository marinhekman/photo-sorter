<?php

set_time_limit(0);

// When running as a phar child process, we need to explicitly register
// the phar so its stream wrapper is available for class autoloading.
$pharPath = getenv('PHAR_PATH');
if ($pharPath && file_exists($pharPath)) {
    \Phar::loadPhar($pharPath, 'sort.phar');
    require_once 'phar://sort.phar/vendor/autoload_runtime.php';
} else {
    require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';
}

use App\Kernel;

return function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
