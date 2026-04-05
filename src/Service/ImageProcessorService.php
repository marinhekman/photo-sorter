<?php

namespace App\Service;

/**
 * Executes the actual file moves / deletions based on the scanned state
 * and any label overrides the user has configured.
 */
class ImageProcessorService
{
    public function __construct(
        private readonly ImageScannerService $scanner,
    ) {}

    /**
     * Process all groups.
     * Returns ['moved' => int, 'deleted' => int, 'errors' => string[]]
     */
    public function processAll(): array
    {
        $result = ['moved' => 0, 'deleted' => 0, 'errors' => []];

        foreach ($this->scanner->getGroups() as $groupKey => $group) {
            if ($groupKey === '__sourceDir') continue;
            $this->processGroup($group, $result);
        }

        $this->scanner->clearState();
        return $result;
    }

    private function processGroup(array $group, array &$result): void
    {
        // Apply user label override to target directory
        $baseDir   = dirname($group['targetDir']);
        $targetDir = $baseDir . DIRECTORY_SEPARATOR . $group['label'];

        foreach ($group['files'] as $file) {
            $src = $file['path'];

            if (!file_exists($src)) {
                $result['errors'][] = "$src: source file missing";
                continue;
            }

            if ($file['isDuplicate']) {
                if (@unlink($src)) {
                    $result['deleted']++;
                } else {
                    $result['errors'][] = "$src: could not delete duplicate";
                }
                continue;
            }

            // Rebuild target path under potentially-renamed targetDir
            $targetFile = $targetDir . DIRECTORY_SEPARATOR . basename($file['targetFile']);

            @mkdir($targetDir, 0777, true);

            if (@rename($src, $targetFile)) {
                $result['moved']++;
            } else {
                $result['errors'][] = "$src: could not move to $targetFile";
            }
        }
    }
}
