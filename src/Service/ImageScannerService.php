<?php

namespace App\Service;

class ImageScannerService
{
    private const SUPPORTED = [
        // Images — thumbnail supported
        '.jpg', '.jpeg', '.png', '.webp', '.gif', '.bmp', '.tiff', '.tif',
        // Videos
        '.mp4', '.mov', '.avi', '.mkv', '.3gp', '.wmv', '.m4v', '.mts', '.m2ts',
        // Other
        '.heic', '.heif', '.raw', '.dng', '.cr2', '.nef',
    ];

    private const THUMB_SUPPORTED = ['.jpg', '.jpeg', '.png', '.webp'];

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

    public function initScan(string $sourceDir): int
    {
        if ($this->canResume($sourceDir)) {
            return \count($this->pendingFiles);
        }

        $this->groups         = [];
        $this->pendingFiles   = [];
        $this->labelOverrides = [];
        $this->collectFiles($sourceDir);

        // Sort descending by basename so newest files (date-prefixed) are processed first
        \usort($this->pendingFiles, function(string $a, string $b): int {
            return \strcmp(\basename($b), \basename($a));
        });

        $this->saveState();
        $this->savePending();
        return \count($this->pendingFiles);
    }

    /**
     * Resume an incomplete scan, or reuse a completed scan for the same directory.
     * Only a forced rescan (via the ↺ Rescan button) bypasses this.
     */
    private function canResume(string $sourceDir): bool
    {
        if (!\file_exists($this->stateFile)) return false;

        $data = \json_decode(\file_get_contents($this->stateFile), true);

        if (($data['sourceDir'] ?? '') !== $sourceDir) return false;

        // Resume incomplete scan
        if (\count($this->pendingFiles) > 0) return true;

        // Reuse completed scan if groups are non-empty
        $realGroups = \array_filter(
            \array_keys($this->groups),
            fn($k) => $k !== '__sourceDir'
        );
        return \count($realGroups) > 0;
    }

    public function processBatch(int $batchSize = 20): array
    {
        $batch     = \array_splice($this->pendingFiles, 0, $batchSize);
        $newGroups = [];

        foreach ($batch as $path) {
            $this->processFile($path);
            foreach (\array_keys($this->groups) as $k) {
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

    public function removeGroups(array $keys): void
    {
        foreach ($keys as $key) {
            unset($this->groups[$key]);
        }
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

    /** Directories to skip during scanning */
    private const EXCLUDED_DIRS = [
        '@eaDir',        // Synology NAS extended attributes
        '@Recycle',      // Synology recycle bin
        '#recycle',      // Synology recycle bin (alt)
        '.@__thumb',     // Synology thumbnails
        '__MACOSX',      // macOS archive metadata
        '.Spotlight-V100', // macOS Spotlight index
        '.Trashes',      // macOS trash
        'System Volume Information', // Windows system
        '$RECYCLE.BIN',  // Windows recycle bin
    ];

    private function collectFiles(string $dir): void
    {
        $entries = @\scandir($dir);
        if (!$entries) return;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;

            // Skip hidden directories (starting with .) and known system dirs
            if ($entry[0] === '.' || \in_array($entry, self::EXCLUDED_DIRS, true)) continue;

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
        $pathInfo = \pathinfo($path);
        $ext      = \strtolower('.' . ($pathInfo['extension'] ?? ''));

        // Try EXIF for supported image types
        $exif      = \in_array($ext, self::THUMB_SUPPORTED, true) ? @\exif_read_data($path) : false;
        $dateStr   = null;
        $userLabel = null;

        if ($exif !== false) {
            $dateStr   = $exif['DateTimeOriginal']
                ?? (isset($exif['FileDateTime'])
                    ? \date('Y:m:d H:i:s', $exif['FileDateTime'])
                    : null);
            $userLabel = $this->extractUserLabel($exif);
        }

        // For non-EXIF files, extract date from filename only — skip if not found
        if (!$dateStr) {
            $dateStr = $this->extractDateFromFilename($pathInfo['basename']);
        }

        if (!$dateStr) return; // cannot determine date — leave file untouched

        [$datePart] = \explode(' ', $dateStr);
        [$y, $m, $d] = \explode(':', $datePart);
        $m = \substr($m, 0, 2);

        if (!\checkdate((int)$m, (int)$d, (int)$y)) return;

        // ── User label ───────────────────────────────────────────────────────
        $outputRoot   = \trim(\getenv('PHOTO_SORTER_OUTPUT_ROOT') ?: $this->projectDir);
        $outputRoot   = \rtrim($outputRoot, " \t\n\r\0\x0B" . DIRECTORY_SEPARATOR);
        $parentDir    = $outputRoot . DIRECTORY_SEPARATOR . $y;
        $defaultDir   = $parentDir . DIRECTORY_SEPARATOR . $y . '.' . $m . '.' . $d;
        $defaultLabel = $y . '.' . $m . '.' . $d;

        if ($userLabel) {
            $defaultLabel = $y . '.' . $m . '.' . $d . ' ' . $userLabel;
        }

        $groupKey = $defaultDir;

        // ── Collision / duplicate detection ──────────────────────────────────
        $targetFile  = $defaultDir . DIRECTORY_SEPARATOR . $pathInfo['basename'];
        $isDuplicate = false;
        $isRenamed   = false;
        $finalTarget = $targetFile;

        if (\file_exists($targetFile)) {
            $srcSize   = \filesize($path);
            $srcMd5    = \md5_file($path);
            $siblings  = @\scandir($defaultDir) ?: [];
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
            'path'           => $path,
            'basename'       => $pathInfo['basename'],
            'extension'      => \strtolower($pathInfo['extension'] ?? ''),
            'targetFile'     => $finalTarget,
            'isDuplicate'    => $isDuplicate,
            'isRenamed'      => $isRenamed,
            'makerNote'      => $userLabel,
            'thumbSupported' => \in_array($ext, self::THUMB_SUPPORTED, true),
        ];

        if ($userLabel && !$isDuplicate) {
            $this->groups[$groupKey]['defaultLabel'] = $y . '.' . $m . '.' . $d . ' ' . $userLabel;
        }
    }

    /**
     * Try to extract a date from common Android/camera filename patterns:
     *   20260307_163554.mp4       → 2026:03:07 16:35:54
     *   VID_20260307_163554.mp4   → 2026:03:07 16:35:54
     *   IMG_20260307_163554.jpg   → 2026:03:07 16:35:54
     *   2026-03-07 16.35.54.mp4  → 2026:03:07 16:35:54
     */
    private function extractDateFromFilename(string $basename): ?string
    {
        if (\preg_match('/(?:^|[_\-])(\d{4})(\d{2})(\d{2})[_\-]?(\d{2})?(\d{2})?(\d{2})?/i', $basename, $m)) {
            [$y, $mo, $d] = [$m[1], $m[2], $m[3]];
            $h  = $m[4] ?? '00';
            $mi = $m[5] ?? '00';
            $s  = $m[6] ?? '00';
            if (\checkdate((int)$mo, (int)$d, (int)$y)) {
                return "$y:$mo:$d $h:$mi:$s";
            }
        }

        if (\preg_match('/(\d{4})[-_](\d{2})[-_](\d{2})[ _](\d{2})[.\-](\d{2})[.\-](\d{2})/i', $basename, $m)) {
            if (\checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return "$m[1]:$m[2]:$m[3] $m[4]:$m[5]:$m[6]";
            }
        }

        return null;
    }

    /**
     * Try to extract a user-supplied folder label from the EXIF Artist field.
     * Set via Open Camera: Settings → Photo settings → Artist.
     */
    private function extractUserLabel(array $exif): ?string
    {
        $value = $exif['Artist'] ?? null;
        if (!$value) return null;

        $clean = \preg_replace('/[^\x20-\x7E]/', '', (string)$value);
        $clean = \trim($clean);

        return ($clean !== '' && \strlen($clean) <= 64) ? $clean : null;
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
