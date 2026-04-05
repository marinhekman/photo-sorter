<?php

namespace App\Service;

/**
 * Extracts the embedded EXIF thumbnail from a JPEG file.
 * Falls back to GD-based generation if no embedded thumbnail is found.
 *
 * The thumbnail source ('exif' or 'gd') is encoded in the cache filename
 * so it is always known, even on repeat loads from cache.
 */
class ThumbnailService
{
    private string $cacheDir;

    public function __construct(
        private readonly string $projectDir,
        private readonly int    $thumbSize,
    ) {
        $this->cacheDir = $projectDir . '/var/thumbs';
    }

    /**
     * Returns ['path' => string|null, 'source' => 'exif'|'gd'|null]
     * Source is always known — it is encoded in the cache filename suffix.
     */
    public function getThumbnailInfo(string $imagePath): array
    {
        if (!\file_exists($imagePath)) return ['path' => null, 'source' => null];

        @\mkdir($this->cacheDir, 0777, true);

        $cacheKey = \md5($imagePath . \filemtime($imagePath));

        // Check for existing cached file — source is encoded in the filename suffix
        foreach (['exif', 'gd'] as $source) {
            $cachePath = $this->cachePath($cacheKey, $source);
            if (\file_exists($cachePath)) {
                return ['path' => $cachePath, 'source' => $source];
            }
        }

        // Generate and cache with source suffix
        $embedded = $this->extractEmbedded($imagePath);
        if ($embedded !== null) {
            $cachePath = $this->cachePath($cacheKey, 'exif');
            \file_put_contents($cachePath, $embedded);
            return ['path' => $cachePath, 'source' => 'exif'];
        }

        $cachePath = $this->cachePath($cacheKey, 'gd');
        $path      = $this->generateWithGd($imagePath, $cachePath);
        return ['path' => $path, 'source' => $path ? 'gd' : null];
    }

    /**
     * Convenience wrapper — returns path only.
     */
    public function getThumbnailPath(string $imagePath): ?string
    {
        return $this->getThumbnailInfo($imagePath)['path'];
    }

    // -------------------------------------------------------------------------

    private function cachePath(string $key, string $source): string
    {
        return $this->cacheDir . DIRECTORY_SEPARATOR . $key . '.' . $source . '.jpg';
    }

    /**
     * Extract the embedded JPEG thumbnail via exif_thumbnail().
     * Returns raw JPEG bytes or null if not available.
     */
    private function extractEmbedded(string $path): ?string
    {
        $data = @\exif_thumbnail($path);
        if ($data === false || $data === '') return null;
        return $data;
    }

    /**
     * GD fallback — used only when no embedded thumbnail exists.
     */
    private function generateWithGd(string $src, string $dest): ?string
    {
        $info = @\getimagesize($src);
        if (!$info) return null;

        $srcImg = match ($info[2]) {
            IMAGETYPE_JPEG => @\imagecreatefromjpeg($src),
            IMAGETYPE_PNG  => @\imagecreatefrompng($src),
            IMAGETYPE_WEBP => @\imagecreatefromwebp($src),
            default        => null,
        };
        if (!$srcImg) return null;

        $exif        = @\exif_read_data($src);
        $orientation = $exif['Orientation'] ?? 1;
        $srcImg      = $this->fixOrientation($srcImg, $orientation);

        $w    = \imagesx($srcImg);
        $h    = \imagesy($srcImg);
        $size = $this->thumbSize;

        if ($w > $h) {
            [$offsetX, $offsetY, $sq] = [(int)(($w - $h) / 2), 0, $h];
        } else {
            [$offsetX, $offsetY, $sq] = [0, (int)(($h - $w) / 2), $w];
        }

        $thumb = \imagecreatetruecolor($size, $size);
        \imagecopyresampled($thumb, $srcImg, 0, 0, $offsetX, $offsetY, $size, $size, $sq, $sq);

        $ok = \imagejpeg($thumb, $dest, 80);
        \imagedestroy($srcImg);
        \imagedestroy($thumb);

        return $ok ? $dest : null;
    }

    private function fixOrientation(\GdImage $img, int $orientation): \GdImage
    {
        return match ($orientation) {
            3 => \imagerotate($img, 180, 0),
            6 => \imagerotate($img, -90, 0),
            8 => \imagerotate($img, 90, 0),
            default => $img,
        };
    }
}