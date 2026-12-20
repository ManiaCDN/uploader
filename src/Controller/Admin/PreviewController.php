<?php
/**
 * Admin-only file preview for the review workflow.
 *
 * Iteration 1 serves native browser previews (images, video, audio)
 * plus an escaped, truncated text viewer. Iteration 2 adds a
 * read-only ZIP directory index; supported files inside an archive
 * can be previewed via the "entry" parameter (nested .zip entries
 * excluded). Converted formats (dds, mux, ...) are handled in later
 * iterations.
 */

namespace App\Controller\Admin;

use App\Entity\Path;
use App\Service\AudioPreviewService;
use App\Service\ImagePreviewConverter;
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
    private ImagePreviewConverter $imagePreviewConverter;
    private AudioPreviewService $audioPreviewService;

    public function __construct(
        AuthorizationCheckerInterface $authChecker,
        PreviewTypeResolver $previewTypeResolver,
        ZipPreviewService $zipPreviewService,
        ImagePreviewConverter $imagePreviewConverter,
        AudioPreviewService $audioPreviewService
    ) {
        $this->authChecker = $authChecker;
        $this->previewTypeResolver = $previewTypeResolver;
        $this->zipPreviewService = $zipPreviewService;
        $this->imagePreviewConverter = $imagePreviewConverter;
        $this->audioPreviewService = $audioPreviewService;
    }

    /**
     * Renders the HTML preview page for a single file, or for a single
     * entry inside a ZIP archive when "entry" is given.
     *
     * @param Request $request expects a "file" query parameter and an
     *                         optional "entry"/"zip_path" parameter
     * @return Response
     */
    public function show(Request $request): Response
    {
        $this->denyNonAdmin();

        $path = $this->resolveFilePath($request);
        $entry = $request->query->get('entry');

        if (null !== $entry) {
            return $this->showZipEntry($path, $entry);
        }

        $previewType = $this->resolvePreviewType($path);

        $text = null;
        $textTruncated = false;
        if (PreviewTypeResolver::TYPE_TEXT === $previewType) {
            [$text, $textTruncated] = $this->readTextPreview($path);
        }

        $audioTags = null;
        if (PreviewTypeResolver::TYPE_AUDIO === $previewType) {
            $audioTags = $this->readAudioTags($path->getAbsolutePath());
        }

        $zipListing = null;
        if (PreviewTypeResolver::TYPE_ZIP === $previewType) {
            $query = $request->query->all();
            $zipPath = $query['zip_path'] ?? '';
            $zipListing = $this->loadZipListing(
                $path,
                is_string($zipPath) ? $zipPath : ''
            );
        }

        return $this->render('admin/review/preview.html.twig', [
            'file' => $path->getString(),
            'entry' => null,
            'preview_type' => $previewType,
            'text' => $text,
            'text_truncated' => $textTruncated,
            'zip_listing' => $zipListing,
            'asset_params' => ['file' => $path->getString()],
            'audio_tags' => $audioTags,
        ]);
    }

    /**
     * Serves the file itself - or a single entry of a ZIP archive -
     * inline so media elements can load it.
     *
     * @param Request $request expects a "file" query parameter and an
     *                         optional "entry" parameter
     * @return Response
     */
    public function asset(Request $request): Response
    {
        $this->denyNonAdmin();

        $path = $this->resolveFilePath($request);
        $entry = $request->query->get('entry');

        if (null !== $entry) {
            return $this->streamZipEntryAsset($path, $entry);
        }

        $previewType = $this->resolvePreviewType($path);
        if (PreviewTypeResolver::TYPE_ZIP === $previewType) {
            // a ZIP's "asset" is its directory index, not raw bytes
            throw new NotFoundHttpException('ZIP archives have no file asset.');
        }

        $absolutePath = $path->getAbsolutePath();

        if ($this->imagePreviewConverter->supportsConversion($path->getString())) {
            return $this->convertedImageResponse($absolutePath, basename($path->getString()));
        }

        if ($this->audioPreviewService->supportsConversion($path->getString())) {
            return $this->convertedAudioResponse($absolutePath, basename($path->getString()));
        }

        $finfo = new \finfo(FILEINFO_MIME);
        $mimeType = $finfo->file($absolutePath) ?: 'application/octet-stream';

        $response = new BinaryFileResponse($absolutePath);
        $this->setInlineHeaders($response, $mimeType, basename($path->getString()));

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
     * @param string $zipPath requested directory inside the archive
     * @return array directory listing from ZipPreviewService
     * @throws NotFoundHttpException for unsafe zip_path values or
     *                               unreadable/corrupt archives
     */
    private function loadZipListing(Path $path, string $zipPath): array
    {
        try {
            return $this->zipPreviewService->getDirectoryListing(
                $path->getAbsolutePath(),
                $zipPath
            );
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Invalid ZIP path.', $e);
        } catch (\RuntimeException $e) {
            throw new NotFoundHttpException('Not a readable ZIP archive.', $e);
        }
    }

    /**
     * Renders the preview page for a single file entry inside a ZIP
     * archive. Uses the same preview types as regular uploads;
     * unsupported entries and nested .zip archives are rejected.
     *
     * @param Path $path validated path of the archive
     * @param mixed $entry raw "entry" query parameter
     * @return Response
     * @throws NotFoundHttpException
     */
    private function showZipEntry(Path $path, $entry): Response
    {
        $context = $this->resolveZipEntry($path, $entry);

        $text = null;
        $textTruncated = false;
        $audioTags = null;
        try {
            $archive = $context['archive'];
            if (PreviewTypeResolver::TYPE_TEXT === $context['preview_type']) {
                try {
                    [$text, $textTruncated] = $this->zipPreviewService->readEntryText(
                        $archive,
                        $context['name'],
                        self::TEXT_PREVIEW_MAX_BYTES
                    );
                } catch (\RuntimeException $e) {
                    throw new NotFoundHttpException('ZIP entry not readable.', $e);
                }
            } elseif (PreviewTypeResolver::TYPE_AUDIO === $context['preview_type']) {
                $audioTags = $this->readZipEntryAudioTags($archive, $context);
            }
        } finally {
            $context['archive']->close();
        }

        return $this->render('admin/review/preview.html.twig', [
            'file' => $path->getString(),
            'entry' => $context['path'],
            'preview_type' => $context['preview_type'],
            'text' => $text,
            'text_truncated' => $textTruncated,
            'zip_listing' => null,
            'asset_params' => [
                'file' => $path->getString(),
                'entry' => $context['path'],
            ],
            'audio_tags' => $audioTags,
        ]);
    }

    /**
     * Streams a single file entry of a ZIP archive inline. The entry
     * bytes are copied from the archive stream to a temporary file and
     * served from there, so they are never loaded into memory as a
     * whole.
     *
     * @param Path $path validated path of the archive
     * @param mixed $entry raw "entry" query parameter
     * @return Response
     * @throws NotFoundHttpException
     */
    private function streamZipEntryAsset(Path $path, $entry): Response
    {
        $context = $this->resolveZipEntry($path, $entry);

        $stream = $this->zipPreviewService->getEntryStream(
            $context['archive'],
            $context['name']
        );
        if (false === $stream) {
            $context['archive']->close();
            throw new NotFoundHttpException('ZIP entry not readable.');
        }

        // The entry is copied to a temp file so it can be served through
        // BinaryFileResponse without loading it into memory; the file is
        // deleted automatically after the response is sent.
        //
        // StreamedResponse would avoid the temp file entirely and streams
        // correctly in production, but Symfony's StreamedResponseListener
        // flushes the content during kernel.response, which bypasses the
        // KernelBrowser output buffer in tests - the body can neither be
        // asserted nor captured. If a future Symfony version fixes this,
        // switching to StreamedResponse is a small change.
        $tempFile = $this->writeEntryToTempFile($stream, $context['archive']);
        $filename = basename($context['path']);

        if ($this->imagePreviewConverter->supportsConversion($context['path'])) {
            try {
                return $this->convertedImageResponse($tempFile, basename($context['path']));
            } finally {
                unlink($tempFile);
            }
        }

        if ($this->audioPreviewService->supportsConversion($context['path'])) {
            try {
                return $this->convertedAudioResponse($tempFile, basename($context['path']));
            } finally {
                unlink($tempFile);
            }
        }

        $finfo = new \finfo(FILEINFO_MIME);
        $mimeType = $finfo->file($tempFile) ?: 'application/octet-stream';

        $response = new BinaryFileResponse($tempFile);
        $response->deleteFileAfterSend();
        $this->setInlineHeaders($response, $mimeType, $filename);

        return $response;
    }

    /**
     * Converts an image file to PNG and wraps the blob in an inline
     * response.
     *
     * @param string $absolutePath path of the source image
     * @param string $filename download filename hint
     * @return Response
     * @throws NotFoundHttpException when the conversion fails
     */
    private function convertedImageResponse(string $absolutePath, string $filename): Response
    {
        try {
            $png = $this->imagePreviewConverter->convertToPng($absolutePath);
        } catch (\RuntimeException $e) {
            throw new NotFoundHttpException('Image conversion failed.', $e);
        }

        $response = new Response($png);
        $this->setInlineHeaders($response, 'image/png', $filename);

        return $response;
    }

    /**
     * Converts a MUX file to OGG and wraps the blob in an inline
     * response.
     *
     * @param string $absolutePath path of the source .mux file
     * @param string $filename download filename hint
     * @return Response
     * @throws NotFoundHttpException when the conversion fails
     */
    private function convertedAudioResponse(string $absolutePath, string $filename): Response
    {
        try {
            $ogg = $this->audioPreviewService->convertToOgg($absolutePath);
        } catch (\RuntimeException $e) {
            throw new NotFoundHttpException('Audio conversion failed.', $e);
        }

        $response = new Response($ogg);
        $this->setInlineHeaders($response, 'audio/ogg', $filename);

        return $response;
    }

    /**
     * Reads audio tags for a regular file. Returns null when the
     * metadata cannot be determined so the player still works.
     *
     * @param string $absolutePath
     * @return array<string, string>|null
     */
    private function readAudioTags(string $absolutePath): ?array
    {
        try {
            return $this->audioPreviewService->getFileMetadata($absolutePath);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Reads audio tags for a ZIP entry. The entry stream is consumed
     * by the service; returns null when analysis fails.
     *
     * @param \ZipArchive $archive opened archive
     * @param array{archive: \ZipArchive, name: string, path: string, preview_type: string} $context
     * @return array<string, string>|null
     */
    private function readZipEntryAudioTags(\ZipArchive $archive, array $context): ?array
    {
        $stream = $this->zipPreviewService->getEntryStream($archive, $context['name']);
        if (false === $stream) {
            return null;
        }

        try {
            return $this->audioPreviewService->getStreamMetadata($stream, $context['path']);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Sets the headers shared by all inline preview assets.
     *
     * @param Response $response
     * @param string $mimeType
     * @param string $filename
     */
    private function setInlineHeaders(Response $response, string $mimeType, string $filename): void
    {
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store, must-revalidate');
        $response->headers->set(
            'Content-Disposition',
            $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename)
        );
    }

    /**
     * Copies an entry stream into a temporary file, then closes the
     * stream and the archive.
     *
     * @param resource $stream readable stream of the entry
     * @param \ZipArchive $archive opened archive the stream belongs to
     * @return string path of the temporary file
     * @throws \RuntimeException when the temp file cannot be created
     */
    private function writeEntryToTempFile($stream, \ZipArchive $archive): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'zip_entry_');
        if (false === $tempFile) {
            fclose($stream);
            $archive->close();
            throw new \RuntimeException('Cannot create temporary file for ZIP entry.');
        }

        $handle = fopen($tempFile, 'wb');
        if (false === $handle) {
            fclose($stream);
            $archive->close();
            unlink($tempFile);
            throw new \RuntimeException('Cannot write temporary file for ZIP entry.');
        }

        stream_copy_to_stream($stream, $handle);
        fclose($handle);
        fclose($stream);
        $archive->close();

        return $tempFile;
    }

    /**
     * Validates the outer file as a ZIP archive, resolves and opens the
     * requested entry and determines its preview type.
     *
     * @param Path $path validated path of the outer file
     * @param mixed $entry raw "entry" query parameter
     * @return array{archive: \ZipArchive, name: string, path: string, preview_type: string}
     * @throws NotFoundHttpException
     */
    private function resolveZipEntry(Path $path, $entry): array
    {
        if (!is_string($entry)) {
            throw new NotFoundHttpException('Invalid ZIP entry parameter.');
        }

        if (PreviewTypeResolver::TYPE_ZIP !== $this->previewTypeResolver->resolve($path->getString())) {
            throw new NotFoundHttpException('Entries are only supported for ZIP archives.');
        }

        try {
            $context = $this->zipPreviewService->openEntry(
                $path->getAbsolutePath(),
                $entry
            );
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Invalid ZIP entry.', $e);
        } catch (\RuntimeException $e) {
            throw new NotFoundHttpException('Not a readable ZIP archive.', $e);
        }

        // only the basename matters for the preview type; nested .zip
        // entries resolve to TYPE_ZIP and are rejected to avoid recursion
        $previewType = $this->previewTypeResolver->resolve(
            basename($context['path'])
        );
        if (null === $previewType || PreviewTypeResolver::TYPE_ZIP === $previewType) {
            $context['archive']->close();
            throw new NotFoundHttpException('Preview not supported for this ZIP entry.');
        }

        $context['preview_type'] = $previewType;

        return $context;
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
