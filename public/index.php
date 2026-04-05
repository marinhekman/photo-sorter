<?php

// No execution time limit — scanning large directories can take a while.
// Individual batch requests are fast; only the initial file collection
// and thumbnail generation may take longer on first run.
set_time_limit(0);

use App\Kernel;

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

return function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
