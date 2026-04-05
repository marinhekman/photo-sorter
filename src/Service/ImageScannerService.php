<?php

namespace App\Service;

class ImageScannerService
{
    private const SUPPORTED = ['.jpg', '.jpeg'];

    private array $groups = [];
    private array $labelOverrides = [];
    private array $pendingFiles = [];

    private string $stateFile;
    private string $pendingFile;

    public function __construct(
        private readonly string $projectDir,
    ) {
        $this->stateFile   = $projectDir . '/var/sort_state.json';
        $this->pendingFile = $projectDir . '/var/sort_pending.json';
        $this->loadState();
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Phase 1: collect all image file paths (fast, no EXIF).
     * Resets any previous scan state.
     */
    public function initScan(string $sourceDir): int
    {
        // Resume an incomplete scan for the same directory
        if ($this->canResume($sourceDir)) {
            return \count($this->pendingFiles);
        }

        // Otherwise always start fresh
        $this->groups         = [];
        $this->pendingFiles   = [];
        $this->labelOverrides = [];
        $this->collectFiles($sourceDir);
        $this->saveState();
        $this->savePending();
        return \count($this->pendingFiles);
    }

    /**
     * Only resume if we have pending files left from an incomplete scan
     * of the exact same source directory. Never reuse a completed scan.
     */
    private function canResume(string $sourceDir): bool
    {
        if (\count($this->pendingFiles) === 0) return false;

        $data = \file_exists($this->stateFile)
            ? \json_decode(\file_get_contents($this->stateFile), true)
            : [];

        return ($data['sourceDir'] ?? '') === $sourceDir;
    }

    /**
     * Phase 2: process up to $batchSize pending files.
     * Returns ['processed' => int, 'remaining' => int, 'newGroups' => array]
     */
    public function processBatch(int $batchSize = 20): array
    {
        $batch     = \array_splice($this->pendingFiles, 0, $batchSize);
        $newGroups = [];

        foreach ($batch as $path) {
            $keysBefore = \array_keys($this->groups);
            $this->processFile($path);
            $keysAfter = \array_keys($this->groups);
            foreach ($keysAfter as $k) {
                if ($k !== '__sourceDir') $newGroups[$k] = true;
            }
        }

        $this->saveState();
        $this->savePending();

        $result = [];
        foreach (\array_keys($newGroups) as $k) {
            if (isset($this->groups[$k])) {
                $g          = $this->groups[$k];
                $g['label'] = $this->labelOverrides[$k] ?? $g['defaultLabel'];
                $result[$k] = $g;
            }
        }

        return [
            'processed' => \count($batch),
            'remaining' => \count($this->pendingFiles),
            'newGroups' => $result,
        ];
    }

    /** Return all groups (with label overrides applied). */
    public function getGroups(): array
    {
        $out = [];
        foreach ($this->groups as $defaultKey => $group) {
            if ($defaultKey === '__sourceDir') continue;
            $group['label'] = $this->labelOverrides[$defaultKey] ?? $group['defaultLabel'];
            $out[$defaultKey] = $group;
        }
        return $out;
    }

    public function getGroup(string $key): ?array
    {
        if (!isset($this->groups[$key])) return null;
        $g          = $this->groups[$key];
        $g['label'] = $this->labelOverrides[$key] ?? $g['defaultLabel'];
        return $g;
    }

    public function setLabelOverride(string $groupKey, string $label): void
    {
        $this->labelOverrides[$groupKey] = $label;
        $this->saveState();
    }

    public function clearState(): void
    {
        $this->groups         = [];
        $this->labelOverrides = [];
        $this->pendingFiles   = [];
        foreach ([$this->stateFile, $this->pendingFile] as $f) {
            if (\file_exists($f)) \unlink($f);
        }
    }

    // -------------------------------------------------------------------------
    // Scanning internals
    // -------------------------------------------------------------------------

    /** Recursively collect all supported image paths — no EXIF read here. */
    private function collectFiles(string $dir): void
    {
        $entries = @\scandir($dir);
        if (!$entries) return;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (\is_dir($path)) {
                $this->collectFiles($path);
            } else {
                $ext = \strtolower(\substr($entry, (int) \strrpos($entry, '.')));
                if (\in_array($ext, self::SUPPORTED, true)) {
                    $this->pendingFiles[] = $path;
                }
            }
        }
        $this->groups['__sourceDir'] = $dir;
    }

    private function processFile(string $path): void
    {
        $exif = @\exif_read_data($path);
        if ($exif === false) return;

        // ── Date resolution ──────────────────────────────────────────────────
        $dateStr = $exif['DateTimeOriginal']
            ?? (isset($exif['FileDateTime'])
                ? \date('Y:m:d H:i:s', $exif['FileDateTime'])
                : null);

        if (!$dateStr) return;

        [$datePart] = \explode(' ', $dateStr);
        [$y, $m, $d] = \explode(':', $datePart);
        $m = \substr($m, 0, 2);

        if (!\checkdate((int)$m, (int)$d, (int)$y)) return;

        // ── User label (Artist or UserComment) ───────────────────────────────
        $userLabel = $this->extractUserLabel($exif);

        // ── Target directory ─────────────────────────────────────────────────
        $outputRoot  = \getenv('PHOTO_SORTER_OUTPUT_ROOT') ?: $this->projectDir;
        $outputRoot  = \rtrim($outputRoot, DIRECTORY_SEPARATOR);
        $parentDir   = $outputRoot . DIRECTORY_SEPARATOR . $y;
        $defaultDir  = $parentDir . DIRECTORY_SEPARATOR . $y . '.' . $m . '.' . $d;
        $defaultLabel = $y . '.' . $m . '.' . $d;

        if ($userLabel) {
            $defaultLabel = $y . '.' . $m . '.' . $d . ' ' . $userLabel;
        }

        $groupKey = $defaultDir;

        // ── Collision / duplicate detection ──────────────────────────────────
        $pathInfo    = \pathinfo($path);
        $targetFile  = $defaultDir . DIRECTORY_SEPARATOR . $pathInfo['basename'];
        $isDuplicate = false;
        $isRenamed   = false;
        $finalTarget = $targetFile;

        if (\file_exists($targetFile)) {
            $srcSize  = \filesize($path);
            $srcMd5   = \md5_file($path);
            $siblings = @\scandir($defaultDir) ?: [];
            $duplicate = false;
            foreach ($siblings as $sib) {
                if ($sib === '.' || $sib === '..') continue;
                $sibPath = $defaultDir . DIRECTORY_SEPARATOR . $sib;
                if (\filesize($sibPath) === $srcSize && \md5_file($sibPath) === $srcMd5) {
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) {
                $isDuplicate = true;
            } else {
                $isRenamed   = true;
                $uid         = \substr(\md5($path . \microtime()), 0, 8);
                $finalTarget = $defaultDir . DIRECTORY_SEPARATOR
                    . $pathInfo['filename'] . '-' . $uid
                    . (empty($pathInfo['extension']) ? '' : '.' . $pathInfo['extension']);
            }
        }

        // ── Collision within current scan batch ──────────────────────────────
        if (!$isDuplicate && isset($this->groups[$groupKey])) {
            foreach ($this->groups[$groupKey]['files'] as $existing) {
                if ($existing['targetFile'] === $finalTarget && !$existing['isDuplicate']) {
                    $uid         = \substr(\md5($path . \microtime()), 0, 8);
                    $isRenamed   = true;
                    $finalTarget = $defaultDir . DIRECTORY_SEPARATOR
                        . $pathInfo['filename'] . '-' . $uid
                        . (empty($pathInfo['extension']) ? '' : '.' . $pathInfo['extension']);
                    break;
                }
            }
        }

        // ── Insert into group ────────────────────────────────────────────────
        if (!isset($this->groups[$groupKey])) {
            $this->groups[$groupKey] = [
                'key'          => $groupKey,
                'defaultLabel' => $defaultLabel,
                'targetDir'    => $defaultDir,
                'files'        => [],
            ];
        }

        $this->groups[$groupKey]['files'][] = [
            'path'        => $path,
            'basename'    => $pathInfo['basename'],
            'targetFile'  => $finalTarget,
            'isDuplicate' => $isDuplicate,
            'isRenamed'   => $isRenamed,
            'makerNote'   => $userLabel,
        ];

        // Last user label in the group wins
        if ($userLabel && !$isDuplicate) {
            $this->groups[$groupKey]['defaultLabel'] = $y . '.' . $m . '.' . $d . ' ' . $userLabel;
        }
    }

    /**
     * Try to extract a user-supplied folder label from EXIF.
     *
     * Priority:
     *   1. Artist      — set as a static session label in Open Camera's settings
     *   2. COMPUTED.UserComment — PHP's decoded version of the binary UserComment
     *                    field. Only accepted if it survives a printable-ASCII filter.
     */
    private function extractUserLabel(array $exif): ?string
    {
        $candidates = [
            $exif['Artist'] ?? null,
            $exif['COMPUTED']['UserComment'] ?? null,
        ];

        foreach ($candidates as $value) {
            if (!$value) continue;
            $clean = \preg_replace('/[^\x20-\x7E]/', '', (string)$value);
            $clean = \trim($clean);
            if ($clean !== '' && \strlen($clean) <= 64) {
                return $clean;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // State persistence
    // -------------------------------------------------------------------------

    private function loadState(): void
    {
        if (\file_exists($this->stateFile)) {
            $data                 = \json_decode(\file_get_contents($this->stateFile), true);
            $this->groups         = $data['groups']         ?? [];
            $this->labelOverrides = $data['labelOverrides'] ?? [];
            // sourceDir is stored at top level, also inside groups['__sourceDir']
        }
        if (\file_exists($this->pendingFile)) {
            $this->pendingFiles = \json_decode(\file_get_contents($this->pendingFile), true) ?? [];
        }
    }

    private function saveState(): void
    {
        @\mkdir(\dirname($this->stateFile), 0777, true);
        \file_put_contents(
            $this->stateFile,
            \json_encode([
                'sourceDir'      => $this->groups['__sourceDir'] ?? '',
                'groups'         => $this->groups,
                'labelOverrides' => $this->labelOverrides,
            ], JSON_PRETTY_PRINT)
        );
    }

    private function savePending(): void
    {
        @\mkdir(\dirname($this->pendingFile), 0777, true);
        \file_put_contents($this->pendingFile, \json_encode($this->pendingFiles));
    }
}
