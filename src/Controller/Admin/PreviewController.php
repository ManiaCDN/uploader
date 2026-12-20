<?php
/**
 * Admin-only file preview for the review workflow.
 *
 * Iteration 1 serves native browser previews (images, video, audio)
 * plus an escaped, truncated text viewer. Iteration 2 adds a
 * read-only ZIP directory index. Converted formats (dds, mux, ...)
 * are handled in later iterations.
 */

namespace App\Controller\Admin;

use App\Entity\Path;
use App\Service\PreviewTypeResolver;
use App\Service\ZipPreviewService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class PreviewController extends AbstractController
{
    /**
     * Maximum number of bytes read for the text preview.
     */
    private const TEXT_PREVIEW_MAX_BYTES = 262144; // 256 KiB

    private AuthorizationCheckerInterface $authChecker;
    private PreviewTypeResolver $previewTypeResolver;
    private ZipPreviewService $zipPreviewService;

    public function __construct(
        AuthorizationCheckerInterface $authChecker,
        PreviewTypeResolver $previewTypeResolver,
        ZipPreviewService $zipPreviewService
    ) {
        $this->authChecker = $authChecker;
        $this->previewTypeResolver = $previewTypeResolver;
        $this->zipPreviewService = $zipPreviewService;
    }

    /**
     * Renders the HTML preview page for a single file.
     *
     * @param Request $request expects a "file" query parameter
     * @return Response
     */
    public function show(Request $request): Response
    {
        $this->denyNonAdmin();

        $path = $this->resolveFilePath($request);
        $previewType = $this->resolvePreviewType($path);

        $text = null;
        $textTruncated = false;
        if (PreviewTypeResolver::TYPE_TEXT === $previewType) {
            [$text, $textTruncated] = $this->readTextPreview($path);
        }

        $zipListing = null;
        if (PreviewTypeResolver::TYPE_ZIP === $previewType) {
            $query = $request->query->all();
            $zipPath = $query['zip_path'] ?? '';
            $zipListing = $this->loadZipListing(
                $path,
                $request,
                is_string($zipPath) ? $zipPath : ''
            );
        }

        return $this->render('admin/review/preview.html.twig', [
            'file' => $path->getString(),
            'preview_type' => $previewType,
            'text' => $text,
            'text_truncated' => $textTruncated,
            'zip_listing' => $zipListing,
        ]);
    }

    /**
     * Serves the file itself inline so media elements can load it.
     *
     * @param Request $request expects a "file" query parameter
     * @return Response
     */
    public function asset(Request $request): Response
    {
        $this->denyNonAdmin();

        $path = $this->resolveFilePath($request);
        $this->resolvePreviewType($path);

        $absolutePath = $path->getAbsolutePath();

        $finfo = new \finfo(FILEINFO_MIME);
        $mimeType = $finfo->file($absolutePath) ?: 'application/octet-stream';

        $response = new BinaryFileResponse($absolutePath);
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store, must-revalidate');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_INLINE,
            basename($path->getString())
        );

        return $response;
    }

    /**
     * @throws AccessDeniedException
     */
    private function denyNonAdmin(): void
    {
        if (false === $this->authChecker->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('Only Admins allowed here.');
        }
    }

    /**
     * Validates the "file" query parameter and returns a legal Path
     * that points to an existing file inside the upload directory.
     *
     * @param Request $request
     * @return Path
     * @throws NotFoundHttpException
     */
    private function resolveFilePath(Request $request): Path
    {
        $file = $request->query->get('file');
        if (!is_string($file) || '' === trim($file)) {
            throw new NotFoundHttpException('Missing file parameter.');
        }

        $path = new Path();
        try {
            $path->fromString($file);
        } catch (\Exception $e) {
            throw new NotFoundHttpException('Invalid file path.');
        }

        if (!is_file($path->getAbsolutePath())) {
            throw new NotFoundHttpException('File not found.');
        }

        return $path;
    }

    /**
     * @param Path $path
     * @return string preview type
     * @throws NotFoundHttpException when the extension is unsupported
     */
    private function resolvePreviewType(Path $path): string
    {
        $previewType = $this->previewTypeResolver->resolve($path->getString());
        if (null === $previewType) {
            throw new NotFoundHttpException('Preview not supported for this file type.');
        }

        return $previewType;
    }

    /**
     * Loads the ZIP directory listing for the preview page.
     *
     * @param Path $path validated path of the archive
     * @param Request $request current request, used for the "limit" parameter
     * @param string $zipPath requested directory inside the archive
     * @return array directory listing from ZipPreviewService
     * @throws NotFoundHttpException for unsafe zip_path values or
     *                               unreadable/corrupt archives
     */
    private function loadZipListing(Path $path, Request $request, string $zipPath): array
    {
        try {
            return $this->zipPreviewService->getDirectoryListing(
                $path->getAbsolutePath(),
                $zipPath,
                $this->resolveZipLimit($request)
            );
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Invalid ZIP path.', $e);
        } catch (\RuntimeException $e) {
            throw new NotFoundHttpException('Not a readable ZIP archive.', $e);
        }
    }

    /**
     * Reads and clamps the "limit" query parameter for ZIP listings.
     *
     * @param Request $request
     * @return int between 1 and ZipPreviewService::MAX_LIMIT
     */
    private function resolveZipLimit(Request $request): int
    {
        $limit = $request->query->get('limit');

        if (null === $limit) {
            return ZipPreviewService::DEFAULT_LIMIT;
        }

        $limit = filter_var($limit, FILTER_VALIDATE_INT);
        if (false === $limit) {
            return ZipPreviewService::DEFAULT_LIMIT;
        }

        return max(1, min(ZipPreviewService::MAX_LIMIT, (int) $limit));
    }

    /**
     * Reads up to TEXT_PREVIEW_MAX_BYTES of a text file.
     *
     * @param Path $path
     * @return array{0: string, 1: bool} content and truncation flag
     */
    private function readTextPreview(Path $path): array
    {
        $handle = fopen($path->getAbsolutePath(), 'rb');
        if (false === $handle) {
            throw new NotFoundHttpException('File not readable.');
        }

        $content = (string) fread($handle, self::TEXT_PREVIEW_MAX_BYTES);
        $truncated = feof($handle) === false;
        fclose($handle);

        return [$content, $truncated];
    }
}
