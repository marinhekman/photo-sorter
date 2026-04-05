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

$phar = new Phar($outputFile, 0, 'sort.phar');
$phar->startBuffering();

$includes = [
    'bin',
    'config',
    'public',
    'src',
    'templates',
    'vendor',
    '.env',
];

$excludeDirs = ['var', 'tests', '.git', 'build'];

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

// Reroute project dir to a writable temp location for var/ (cache, sessions, thumbs)
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photo-sorter';
@mkdir($tmpDir . '/var/cache/prod', 0777, true);
@mkdir($tmpDir . '/var/log',        0777, true);
@mkdir($tmpDir . '/var/thumbs',     0777, true);
define('PHOTO_SORTER_VAR', $tmpDir . '/var');

// Override kernel var dir via env
putenv('APP_VAR_DIR=' . $tmpDir . '/var');

// Load .env from inside the phar
$dotenv = PHAR_ROOT . '/.env';
if (file_exists($dotenv)) {
    foreach (parse_ini_file($dotenv) as $k => $v) {
        if (!getenv($k)) putenv("$k=$v");
    }
}
// Load .env.local from the CWD (outside phar, user-editable)
$localEnv = getcwd() . '/.env.local';
if (file_exists($localEnv)) {
    foreach (parse_ini_file($localEnv) as $k => $v) {
        putenv("$k=$v");
    }
}

require PHAR_ROOT . '/vendor/autoload.php';

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

$input  = new ArgvInput();
$kernel = new Kernel('prod', false);
$app    = new Application($kernel);
$app->setDefaultCommand('app:serve', true);
exit($app->run($input));

__HALT_COMPILER();
STUB;

$phar->setStub($stub);
$phar->stopBuffering();
chmod($outputFile, 0755);

echo "Built sort.phar with $count files.\n";
echo "Run with: php sort.phar [/path/to/photos]\n";
