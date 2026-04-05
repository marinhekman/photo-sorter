<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:serve',
    description: 'Start the built-in web server and open the browser',
)]
class ServeCommand extends Command
{
    public function __construct(
        private readonly int    $serverPort,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::OPTIONAL, 'Source directory to sort')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output root directory');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $sourceDir = $this->normalizePath($input->getArgument('source') ?? \getcwd());

        if (!is_dir($sourceDir)) {
            $io->error("Directory '$sourceDir' does not exist.");
            return Command::FAILURE;
        }

        $sourceDir = realpath($sourceDir);

        // Resolve output root:
        //   1. --output option if provided
        //   2. directory containing sort.phar (when running as phar)
        //   3. current working directory (during development)
        $pharPath   = \Phar::running(false);
        $defaultOut = $pharPath ? \dirname($pharPath) : $this->normalizePath(\getcwd());
        $outputRoot = $this->normalizePath($input->getOption('output') ?? $defaultOut);

        if (!is_dir($outputRoot)) {
            if (!@mkdir($outputRoot, 0777, true)) {
                $io->error("Output directory '$outputRoot' does not exist and could not be created.");
                return Command::FAILURE;
            }
        }

        $outputRoot = \trim(\realpath($outputRoot));
        $port       = $this->serverPort;
        $url        = "http://127.0.0.1:$port/?dir=" . urlencode($sourceDir);

        $io->title('Photo Sorter');
        $io->text("Source directory : <info>$sourceDir</info>");
        $io->text("Output root      : <info>$outputRoot</info>");
        $io->text("Web UI           : <info>$url</info>");
        $io->newLine();
        $io->text('Press <comment>Ctrl+C</comment> to stop the server.');
        $io->newLine();

        $this->openBrowser($url);

        // Resolve public dir — when running as a phar, PHP's built-in server
        // needs a real filesystem path, so we extract public/ to a temp dir.
        $publicDir = $pharPath
            ? $this->extractPublicDir($pharPath)
            : $this->projectDir . '/public';

        if (!$publicDir) {
            $io->error('Could not prepare public directory.');
            return Command::FAILURE;
        }

        $router = $publicDir . '/router.php';

        if (PHP_OS_FAMILY === 'Windows') {
            putenv('PHOTO_SORTER_OUTPUT_ROOT=' . $outputRoot);
            $cmd = sprintf(
                'SET "PHOTO_SORTER_OUTPUT_ROOT=%s" && SET "PHAR_PATH=%s" && %s -S 127.0.0.1:%d -t %s %s',
                $outputRoot,
                $pharPath ?: '',
                PHP_BINARY,
                $port,
                escapeshellarg($publicDir),
                escapeshellarg($router),
            );
        } else {
            $cmd = sprintf(
                'PHOTO_SORTER_OUTPUT_ROOT=%s PHAR_PATH=%s %s -S 127.0.0.1:%d -t %s %s',
                escapeshellarg($outputRoot),
                escapeshellarg($pharPath ?: ''),
                PHP_BINARY,
                $port,
                escapeshellarg($publicDir),
                escapeshellarg($router),
            );
        }

        passthru($cmd);

        return Command::SUCCESS;
    }

    /**
     * Extract public/ from the phar to a temp directory.
     * Uses a stamp file to avoid re-extracting on every run.
     */
    private function extractPublicDir(string $pharPath): ?string
    {
        $tmpDir    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photo-sorter';
        $tmpPublic = $tmpDir . DIRECTORY_SEPARATOR . 'public';
        $stampFile = $tmpDir . DIRECTORY_SEPARATOR . '.phar_mtime';

        $pharMtime = (int) filemtime($pharPath);

        // Reuse existing extraction if phar hasn't changed
        if (is_dir($tmpPublic)
            && file_exists($stampFile)
            && (int) file_get_contents($stampFile) === $pharMtime
        ) {
            return $tmpPublic;
        }

        // Extract public/ from the phar
        try {
            $phar = new \Phar($pharPath);
            foreach (new \RecursiveIteratorIterator($phar) as $file) {
                /** @var \PharFileInfo $file */
                $rel = ltrim(
                    str_replace(
                        'phar://' . str_replace('\\', '/', $pharPath) . '/',
                        '',
                        str_replace('\\', '/', $file->getPathname())
                    ),
                    '/'
                );
                if (!str_starts_with($rel, 'public/')) continue;

                $dest = $tmpPublic . DIRECTORY_SEPARATOR . substr($rel, 7);
                @mkdir(dirname($dest), 0777, true);
                file_put_contents($dest, file_get_contents($file->getPathname()));
            }
        } catch (\Exception $e) {
            return null;
        }

        file_put_contents($stampFile, (string) $pharMtime);
        return $tmpPublic;
    }

    private function openBrowser(string $url): void
    {
        $escaped = escapeshellarg($url);
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen("start $url", 'r'));
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            exec("open $escaped");
        } else {
            exec("xdg-open $escaped 2>/dev/null || sensible-browser $escaped 2>/dev/null &");
        }
    }

    private function normalizePath(string $path): string
    {
        if (PHP_OS_FAMILY !== 'Windows') return $path;

        if (\preg_match('#^/([a-zA-Z])(/.*)$#', $path, $m)) {
            $path = \strtoupper($m[1]) . ':' . \str_replace('/', '\\', $m[2]);
        }

        return \rtrim($path, '\\/');
    }
}
