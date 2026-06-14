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
        //   2. current working directory
        $defaultOut = $this->normalizePath(\getcwd());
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

        // Store source dir in a temp file so any browser connecting gets it
        $configFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photo-sorter-config.json';
        \file_put_contents($configFile, \json_encode([
            'sourceDir' => $sourceDir,
            'outputRoot' => $outputRoot,
        ]));

        $io->title('Photo Sorter');
        $io->text("Source directory : <info>$sourceDir</info>");
        $io->text("Output root      : <info>$outputRoot</info>");
        $io->text("Web UI           : <info>$url</info>");
        $io->newLine();
        $io->text('Press <comment>Ctrl+C</comment> to stop the server.');
        $io->newLine();

        $this->openBrowser($url);

        $router    = $this->projectDir . '/public/router.php';
        $publicDir = $this->projectDir . '/public';

        if (PHP_OS_FAMILY === 'Windows') {
            putenv('PHOTO_SORTER_OUTPUT_ROOT=' . $outputRoot);
            $cmd = sprintf(
                'SET "PHOTO_SORTER_OUTPUT_ROOT=%s" && SET "PHOTO_SORTER_CONFIG=%s" && %s -S 0.0.0.0:%d -t %s %s',
                $outputRoot,
                $configFile,
                PHP_BINARY,
                $port,
                escapeshellarg($publicDir),
                escapeshellarg($router),
            );
        } else {
            $cmd = sprintf(
                'PHOTO_SORTER_OUTPUT_ROOT=%s PHOTO_SORTER_CONFIG=%s %s -S 0.0.0.0:%d -t %s %s',
                escapeshellarg($outputRoot),
                escapeshellarg($configFile),
                PHP_BINARY,
                $port,
                escapeshellarg($publicDir),
                escapeshellarg($router),
            );
        }

        passthru($cmd);

        return Command::SUCCESS;
    }

    private function getNetworkIp(): ?string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $output = shell_exec('powershell -command "(Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -ne \'127.0.0.1\' } | Select-Object -First 1).IPAddress"');
            return $output ? trim($output) : null;
        }
        $output = shell_exec("hostname -I 2>/dev/null | awk '{print $1}'");
        return $output ? trim($output) : null;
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
