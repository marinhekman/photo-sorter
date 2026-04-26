<?php

namespace App\Controller;

use App\Service\ImageScannerService;
use App\Service\ThumbnailService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api')]
class ApiController extends AbstractController
{
    private const BATCH_SIZE = 20;

    public function __construct(
        private readonly ImageScannerService $scanner,
        private readonly ThumbnailService    $thumbnails,
        private readonly int $thumbsLoadMore,
        private readonly int $thumbsInitial,
    ) {}

    /**
     * Force a fresh scan, ignoring any cached state.
     * POST /api/scan/init  { dir, force: true }
     */
None    #[Route('/scan/init', name: 'api_scan_init', methods: ['POST'])]
    public function scanInit(Request $request): JsonResponse
    {
        $data  = \json_decode($request->getContent(), true);
        $dir   = $this->normalizePath($data['dir'] ?? '');
        $force = (bool)($data['force'] ?? false);

        if (!$dir || !\is_dir($dir)) {
            return $this->json(['ok' => false, 'error' => 'Invalid directory'], 400);
        }

        if ($force) {
            $this->scanner->clearState();
        }

        $total = $this->scanner->initScan($dir);
        return $this->json([
            'ok'        => true,
            'total'     => $total,
            'batchSize' => self::BATCH_SIZE,
            'cached'    => !$force && $total === 0, // all already processed
        ]);
    }

    /**
     * Phase 2: process one batch of files and return any new/updated groups.
     * POST /api/scan/batch
     */
    #[Route('/scan/batch', name: 'api_scan_batch', methods: ['POST'])]
    public function scanBatch(): JsonResponse
    {
        $result = $this->scanner->processBatch(self::BATCH_SIZE);

        $groups = [];
        foreach ($result['newGroups'] as $key => $group) {
            $groups[$key] = $this->shapeGroup($group);
        }

        return $this->json([
            'ok'        => true,
            'processed' => $result['processed'],
            'remaining' => $result['remaining'],
            'done'      => $result['remaining'] === 0,
            'groups'    => $groups,
        ]);
    }

    /**
     * Rename a group label.
     * POST /api/rename  { groupKey, label }
     */
    #[Route('/rename', name: 'api_rename', methods: ['POST'])]
    public function rename(Request $request): JsonResponse
    {
        $data     = \json_decode($request->getContent(), true);
        $groupKey = $data['groupKey'] ?? '';
        $label    = \trim($data['label'] ?? '');

        if (!$groupKey || !$label) {
            return $this->json(['ok' => false, 'error' => 'Missing groupKey or label'], 400);
        }

        $label = \str_replace(['/', '\\', '..'], '_', $label);
        $this->scanner->setLabelOverride($groupKey, $label);
        return $this->json(['ok' => true, 'label' => $label]);
    }

    /**
     * Return a JPEG thumbnail for a source image.
     * GET /api/thumb?path=/absolute/path/to/image.jpg
     */
    #[Route('/thumb', name: 'api_thumb', methods: ['GET'])]
    public function thumb(Request $request): Response
    {
        $path = $request->query->get('path', '');

        if (!$this->isAllowedPath($path)) {
            return new Response('Forbidden', 403);
        }

        $thumbPath = $this->thumbnails->getThumbnailPath($path);
        if (!$thumbPath) {
            return new Response('Not found', 404);
        }

        return new BinaryFileResponse($thumbPath, 200, [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Load more thumbnails for a group (pagination).
     * GET /api/more?groupKey=...&offset=10
     */
    #[Route('/more', name: 'api_more', methods: ['GET'])]
    public function more(Request $request): JsonResponse
    {
        $groupKey = $request->query->get('groupKey', '');
        $offset   = \max(0, (int) $request->query->get('offset', 0));

        $group = $this->scanner->getGroup($groupKey);
        if (!$group) {
            return $this->json(['ok' => false, 'error' => 'Group not found'], 404);
        }

        $slice = \array_slice($group['files'], $offset, $this->thumbsLoadMore);
        $total = \count($group['files']);

        $items = \array_map(fn($f) => $this->shapeFile($f), $slice);

        return $this->json([
            'ok'      => true,
            'items'   => $items,
            'offset'  => $offset + \count($slice),
            'hasMore' => ($offset + \count($slice)) < $total,
            'total'   => $total,
        ]);
    }

    /**
     * Stream a video file for the modal player.
     * GET /api/video?path=/absolute/path/to/video.mp4
     */
    #[Route('/video', name: 'api_video', methods: ['GET'])]
    public function video(Request $request): Response
    {
        $path = $request->query->get('path', '');

        if (!$this->isAllowedPath($path)) {
            return new Response('Forbidden', 403);
        }

        if (!\file_exists($path)) {
            return new Response('Not found', 404);
        }

        $ext      = \strtolower(\pathinfo($path, PATHINFO_EXTENSION));
        $mimeMap  = [
            'mp4'  => 'video/mp4',
            'mov'  => 'video/quicktime',
            'm4v'  => 'video/mp4',
            'avi'  => 'video/x-msvideo',
            'mkv'  => 'video/x-matroska',
            '3gp'  => 'video/3gpp',
            'wmv'  => 'video/x-ms-wmv',
            'mts'  => 'video/mp2t',
            'm2ts' => 'video/mp2t',
        ];
        $mime = $mimeMap[$ext] ?? 'video/mp4';

        return new BinaryFileResponse($path, 200, [
            'Content-Type' => $mime,
        ]);
    }



    private function shapeFile(array $f): array
    {
        $thumbSupported = $f['thumbSupported'] ?? false;
        $info = $thumbSupported
            ? $this->thumbnails->getThumbnailInfo($f['path'])
            : ['path' => null, 'source' => null];

        return [
            'path'           => $f['path'],
            'basename'       => $f['basename'],
            'extension'      => $f['extension'] ?? '',
            'targetFile'     => \basename($f['targetFile']),
            'isDuplicate'    => $f['isDuplicate'],
            'isRenamed'      => $f['isRenamed'],
            'thumbSupported' => $thumbSupported,
            'thumbUrl'       => $thumbSupported ? '/api/thumb?path=' . \urlencode($f['path']) : null,
            'thumbSource'    => $info['source'],
        ];
    }

    private function shapeGroup(array $group): array
    {
        $files = \array_slice($group['files'], 0, $this->thumbsInitial);

        // True if any file in the group has a user-supplied EXIF Artist label
        $hasExifLabel = !empty(\array_filter(
            $group['files'],
            fn($f) => !empty($f['makerNote'])
        ));

        return [
            'key'          => $group['key'],
            'label'        => $group['label'],
            'hasExifLabel' => $hasExifLabel,
            'totalFiles'   => \count($group['files']),
            'files'        => \array_map(fn($f) => $this->shapeFile($f), $files),
            'hasMore'      => \count($group['files']) > $this->thumbsInitial,
            'hiddenCount'  => \max(0, \count($group['files']) - $this->thumbsInitial),
        ];
    }

    private function normalizePath(string $path): string
    {
        if (\PHP_OS_FAMILY !== 'Windows') return $path;
        if (\preg_match('#^/([a-zA-Z])(/.*)$#', $path, $m)) {
            $path = \strtoupper($m[1]) . ':' . \str_replace('/', '\\', $m[2]);
        }
        return \rtrim($path, '\\/');
    }

    private function isAllowedPath(string $path): bool
    {
        if (!$path || !\file_exists($path)) return false;
        foreach ($this->scanner->getGroups() as $key => $group) {
            if ($key === '__sourceDir') continue;
            foreach ($group['files'] as $f) {
                if ($f['path'] === $path) return true;
            }
        }
        return false;
    }
}