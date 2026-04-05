#!/usr/bin/env php
<?php
/**
 * Build script: produces sort.phar in the project root.
 *
 * Usage:
 *   php build/build.php
 *
 * Requirements:
 *   - phar.readonly = Off  in your php.ini (or run: php -d phar.readonly=0 build/build.php)
 *   - composer install --no-dev --optimize-autoloader  must have run first
 */

if (ini_get('phar.readonly')) {
    echo "ERROR: phar.readonly is On.\n";
    echo "Run: php -d phar.readonly=0 build/build.php\n";
    exit(1);
}

$projectDir = dirname(__DIR__);
$outputFile = $projectDir . '/sort.phar';

if (file_exists($outputFile)) {
    unlink($outputFile);
    echo "Removed old sort.phar\n";
}

// Clean up extracted temp dir
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photo-sorter';
if (is_dir($tmpDir)) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($tmpDir);
    echo "Cleaned temp dir\n";
}

// Pre-warm the Symfony cache so it's included in the phar
echo "Warming cache...\n";
$cacheDir = $projectDir . '/var/cache/prod';
if (is_dir($cacheDir)) {
    // Clear existing cache
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($cacheDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
}
passthru(PHP_BINARY . ' ' . escapeshellarg($projectDir . '/bin/console') . ' cache:warmup --env=prod --no-debug');
echo "Cache warmed\n";

$phar = new Phar($outputFile, 0, 'sort.phar');
$phar->startBuffering();

$includes = [
    'bin',
    'config',
    'public',
    'src',
    'templates',
    'vendor',
    'var/cache/prod',
    '.env',
];

$excludeDirs = ['var', 'tests', '.git', 'build', 'node_modules', 'tools'];

echo "Adding files...\n";
$count = 0;

foreach ($includes as $include) {
    $fullPath = $projectDir . '/' . $include;
    if (is_file($fullPath)) {
        $phar->addFile($fullPath, $include);
        $count++;
        continue;
    }
    if (!is_dir($fullPath)) continue;

    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fullPath, RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iter as $file) {
        $rel = ltrim(substr($file->getPathname(), strlen($projectDir)), DIRECTORY_SEPARATOR);
        // Skip unwanted dirs
        $skip = false;
        foreach ($excludeDirs as $ex) {
            if (str_starts_with($rel, $ex . DIRECTORY_SEPARATOR) || $rel === $ex) {
                $skip = true; break;
            }
        }
        if ($skip) continue;
        if (!$file->isFile()) continue;

        $phar->addFile($file->getPathname(), $rel);
        $count++;
    }
}

// ── Stub ─────────────────────────────────────────────────────────────────────
// The stub is what runs when you do `php sort.phar [args]`.
// It bootstraps Symfony's console and runs our ServeCommand.
$stub = <<<'STUB'
#!/usr/bin/env php
<?php
define('PHAR_ROOT', 'phar://sort.phar');
define('PHAR_RUNNING', true);

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photo-sorter';
@mkdir($tmpDir . '/var/cache/prod', 0777, true);
@mkdir($tmpDir . '/var/log',        0777, true);
@mkdir($tmpDir . '/var/thumbs',     0777, true);
putenv('APP_VAR_DIR=' . $tmpDir . '/var');

/**
 * Minimal .env parser — handles comments, blank lines and quoted values.
 * Works inside a phar where parse_ini_file() can fail on complex .env files.
 */
function loadEnvFile(string $path): void {
    if (!file_exists($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;          // skip comments
        if (!str_contains($line, '=')) continue;                  // skip invalid lines
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val);
        // Strip surrounding quotes
        if (strlen($val) >= 2 &&
            (($val[0] === '"' && $val[-1] === '"') ||
             ($val[0] === "'" && $val[-1] === "'"))) {
            $val = substr($val, 1, -1);
        }
        // Strip inline comments (unquoted values only)
        if (($pos = strpos($val, ' #')) !== false) {
            $val = trim(substr($val, 0, $pos));
        }
        if (!getenv($key)) putenv("$key=$val");
    }
}

// Load .env from inside the phar, then .env.local from CWD (user overrides)
loadEnvFile(PHAR_ROOT . '/.env');
loadEnvFile(getcwd() . '/.env.local');

// Set PHAR_PATH so index.php can find vendor/ inside the phar
putenv('PHAR_PATH=' . __FILE__);

require PHAR_ROOT . '/vendor/autoload.php';

use App\Kernel;
use App\Command\ServeCommand;
use App\Service\ImageScannerService;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

$input  = new ArgvInput();
$kernel = new Kernel('prod', false);
$kernel->boot();

$app = new Application($kernel);

// Explicitly register ServeCommand since phar autoconfiguration may not discover it
$container  = $kernel->getContainer();
$serveCmd   = new ServeCommand(
    (int) ($_ENV['SERVER_PORT'] ?? getenv('SERVER_PORT') ?: 8765),
    $kernel->getProjectDir()
);
$app->add($serveCmd);
$app->setDefaultCommand('app:serve', true);
exit($app->run($input));

__HALT_COMPILER();
STUB;

$phar->setStub($stub);
$phar->stopBuffering();
chmod($outputFile, 0755);

echo "Built sort.phar with $count files.\n";
echo "Run with: php sort.phar [/path/to/photos]\n";
