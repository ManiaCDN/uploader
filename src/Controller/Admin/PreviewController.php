<?php
/**
 * Admin-only file preview for the review workflow.
 *
 * Iteration 1 serves native browser previews (images, video, audio)
 * plus an escaped, truncated text viewer. Converted formats
 * (zip, dds, mux, ...) are handled in later iterations.
 */

namespace App\Controller\Admin;

use App\Entity\Path;
use App\Service\PreviewTypeResolver;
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

    public function __construct(
        AuthorizationCheckerInterface $authChecker,
        PreviewTypeResolver $previewTypeResolver
    ) {
        $this->authChecker = $authChecker;
        $this->previewTypeResolver = $previewTypeResolver;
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

        return $this->render('admin/review/preview.html.twig', [
            'file' => $path->getString(),
            'preview_type' => $previewType,
            'text' => $text,
            'text_truncated' => $textTruncated,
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
