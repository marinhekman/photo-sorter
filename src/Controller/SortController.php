<?php

namespace App\Controller;

use App\Service\ImageScannerService;
use App\Service\ImageProcessorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SortController extends AbstractController
{
    public function __construct(
        private readonly ImageScannerService   $scanner,
        private readonly ImageProcessorService $processor,
        private readonly int $thumbsInitial,
        private readonly int $thumbsLoadMore,
    ) {}

    /**
     * Renders the page shell immediately — no scanning here.
     * Scanning is triggered by JS after the page loads.
     */
    #[Route('/', name: 'sort_index')]
    public function index(Request $request): Response
    {
        // Normalize the dir param (handles Git Bash /d/Temp/... style paths on Windows)
        $dir = $this->normalizePath($request->query->get('dir', ''));

        return $this->render('sort/index.html.twig', [
            'dir'            => $dir,
            'thumbsInitial'  => $this->thumbsInitial,
            'thumbsLoadMore' => $this->thumbsLoadMore,
        ]);
    }

    #[Route('/process', name: 'sort_process', methods: ['POST'])]
    public function process(Request $request): Response
    {
        $data         = \json_decode($request->getContent(), true) ?? [];
        $selectedKeys = $data['keys'] ?? [];
        $dir          = $data['dir']  ?? '';
        $result       = $this->processor->processSelected($selectedKeys);
        return $this->render('sort/done.html.twig', [
            'result' => $result,
            'dir'    => $dir,
        ]);
    }

    #[Route('/favicon.ico', name: 'favicon')]
    public function favicon(): Response
    {
        return new Response('', 204);
    }

    private function normalizePath(string $path): string
    {
        if (\PHP_OS_FAMILY !== 'Windows') return $path;
        if (\preg_match('#^/([a-zA-Z])(/.*)$#', $path, $m)) {
            $path = \strtoupper($m[1]) . ':' . \str_replace('/', '\\', $m[2]);
        }
        return \rtrim($path, '\\/');
    }
}
