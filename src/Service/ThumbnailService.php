<?php

namespace App\Service;

/**
 * Extracts the embedded EXIF thumbnail from a JPEG file.
 * Falls back to GD-based generation if no embedded thumbnail is found.
 *
 * Embedded thumbnails are tiny (typically 160x120px) and already cached
 * inside the JPEG — extraction is near-instant and requires no GD processing.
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
     * Returns the absolute path to a cached thumbnail, generating it if needed.
     * Returns null on failure.
     */
    public function getThumbnailPath(string $imagePath): ?string
    {
        if (!\file_exists($imagePath)) return null;

        @\mkdir($this->cacheDir, 0777, true);

        $cacheKey  = \md5($imagePath . \filemtime($imagePath));
        $cachePath = $this->cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.jpg';

        if (\file_exists($cachePath)) return $cachePath;

        // Try embedded EXIF thumbnail first (fast, no GD)
        $embedded = $this->extractEmbedded($imagePath);
        if ($embedded !== null) {
            \file_put_contents($cachePath, $embedded);
            return $cachePath;
        }

        // Fall back to GD for files without an embedded thumbnail
        return $this->generateWithGd($imagePath, $cachePath);
    }

    // -------------------------------------------------------------------------

    /**
     * Extract the embedded JPEG thumbnail from EXIF data.
     * Returns raw JPEG bytes or null if not available.
     */
    private function extractEmbedded(string $path): ?string
    {
        // exif_read_data with sections gives us the THUMBNAIL binary data
        $exif = @\exif_read_data($path, 'THUMBNAIL', true);
        if ($exif === false) return null;

        // The thumbnail is in THUMBNAIL.JPEGInterchangeFormat — but PHP provides
        // a helper: exif_thumbnail() returns the raw bytes directly.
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

        // Respect EXIF orientation
        $exif        = @\exif_read_data($src);
        $orientation = $exif['Orientation'] ?? 1;
        $srcImg      = $this->fixOrientation($srcImg, $orientation);

        $w    = \imagesx($srcImg);
        $h    = \imagesy($srcImg);
        $size = $this->thumbSize;

        // Crop to square from centre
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
