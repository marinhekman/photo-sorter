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

        // Pass output root to the web process via environment.
        // putenv() alone may not be inherited by child processes on Windows,
        // so we prefix it directly onto the command.
        putenv('PHOTO_SORTER_OUTPUT_ROOT=' . $outputRoot);
        $_ENV['PHOTO_SORTER_OUTPUT_ROOT'] = $outputRoot;

        $router = $this->projectDir . '/public/router.php';

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf(
                'SET PHOTO_SORTER_OUTPUT_ROOT=%s && %s -S 127.0.0.1:%d -t %s %s',
                $outputRoot,
                PHP_BINARY,
                $port,
                escapeshellarg($this->projectDir . '/public'),
                escapeshellarg($router),
            );
        } else {
            $cmd = sprintf(
                'PHOTO_SORTER_OUTPUT_ROOT=%s %s -S 127.0.0.1:%d -t %s %s',
                escapeshellarg($outputRoot),
                PHP_BINARY,
                $port,
                escapeshellarg($this->projectDir . '/public'),
                escapeshellarg($router),
            );
        }

        passthru($cmd);

        return Command::SUCCESS;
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

    /**
     * Normalize a path that may come from Git Bash (e.g. /d/Temp/foo)
     * to a Windows path (D:\Temp\foo) when running on Windows.
     */
    private function normalizePath(string $path): string
    {
        if (PHP_OS_FAMILY !== 'Windows') return $path;

        // Convert /d/Temp/foo → D:\Temp\foo
        if (\preg_match('#^/([a-zA-Z])(/.*)$#', $path, $m)) {
            $path = \strtoupper($m[1]) . ':' . \str_replace('/', '\\', $m[2]);
        }

        return \rtrim($path, '\\/');
    }
}
