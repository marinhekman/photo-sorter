<?php

namespace App\Service;

class ImageProcessorService
{
    public function __construct(
        private readonly ImageScannerService $scanner,
    ) {}

    /**
     * Process only the groups whose keys are in $selectedKeys.
     * Returns ['moved' => int, 'deleted' => int, 'errors' => string[]]
     */
    public function processSelected(array $selectedKeys): array
    {
        $result = ['moved' => 0, 'deleted' => 0, 'errors' => []];

        if (empty($selectedKeys)) {
            $result['errors'][] = 'No groups selected.';
            return $result;
        }

        $groups = $this->scanner->getGroups();

        foreach ($selectedKeys as $key) {
            if (!isset($groups[$key])) {
                $result['errors'][] = "Group not found: $key";
                continue;
            }
            $this->processGroup($groups[$key], $result);
        }

        // Only clear state for the processed groups, not the entire scan
        $this->scanner->removeGroups($selectedKeys);

        return $result;
    }

    /**
     * Process all groups (used internally, kept for completeness).
     */
    public function processAll(): array
    {
        $keys   = \array_keys($this->scanner->getGroups());
        $result = $this->processSelected($keys);
        $this->scanner->clearState();
        return $result;
    }

    private function processGroup(array $group, array &$result): void
    {
        $baseDir   = \dirname($group['targetDir']);
        $targetDir = $baseDir . DIRECTORY_SEPARATOR . $group['label'];

        foreach ($group['files'] as $file) {
            $src = $file['path'];

            if (!\file_exists($src)) {
                $result['errors'][] = "$src: source file missing";
                continue;
            }

            if ($file['isDuplicate']) {
                if (@\unlink($src)) {
                    $result['deleted']++;
                } else {
                    $result['errors'][] = "$src: could not delete duplicate";
                }
                continue;
            }

            $targetFile = $targetDir . DIRECTORY_SEPARATOR . \basename($file['targetFile']);
            @\mkdir($targetDir, 0777, true);

            if (@\rename($src, $targetFile)) {
                $result['moved']++;
            } else {
                $result['errors'][] = "$src: could not move to $targetFile";
            }
        }
    }
}
