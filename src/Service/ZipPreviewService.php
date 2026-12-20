<?php
/**
 * Read-only ZIP archive index and entry access for the admin file
 * preview.
 *
 * Lists the entries of a single directory inside an archive without
 * extracting anything, and provides lookup/streaming helpers for
 * previewing individual files stored inside the archive. Everything
 * is computed per request and is never cached.
 */

namespace App\Service;

class ZipPreviewService
{
    /**
     * Extension -> MIME type map used for ZIP entry assets. The asset
     * response headers must be set before the entry stream is sent,
     * so the type cannot be sniffed from the content.
     */
    private const ENTRY_MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'bmp' => 'image/bmp',

        'mp4' => 'video/mp4',
        'webm' => 'video/webm',

        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg',
        'flac' => 'audio/flac',
    ];

    private PreviewTypeResolver $previewTypeResolver;

    public function __construct(PreviewTypeResolver $previewTypeResolver)
    {
        $this->previewTypeResolver = $previewTypeResolver;
    }

    /**
     * Returns the directory listing for $zipPath inside the archive at
     * $archivePath.
     *
     * @param string $archivePath absolute path of the .zip file
     * @param string $zipPath directory inside the archive ('' for the root)
     * @return array{
     *     path: string,
     *     parent: string|null,
     *     directories: array<int, array{name: string, path: string}>,
     *     directories_total: int,
     *     files: array<int, array{name: string, path: string, size: int, modified: int, preview_type: string|null}>,
     *     files_total: int
     * }
     * @throws \InvalidArgumentException when $zipPath is not a safe archive path
     * @throws \RuntimeException when the archive cannot be opened
     */
    public function getDirectoryListing(string $archivePath, string $zipPath): array
    {
        $zipPath = $this->normalizeZipPath($zipPath);

        $archive = $this->openArchive($archivePath);

        try {
            return $this->buildListing($archive, $zipPath);
        } finally {
            $archive->close();
        }
    }

    /**
     * Opens the archive and locates a single file entry inside it.
     *
     * The caller owns the returned ZipArchive and must close it once
     * done (for example after streaming the entry).
     *
     * @param string $archivePath absolute path of the .zip file
     * @param string $entryPath file path inside the archive
     * @return array{archive: \ZipArchive, index: int, path: string}
     *         index is the ZipArchive entry index, path the normalized
     *         entry path inside the archive
     * @throws \InvalidArgumentException when the path is unsafe or the
     *                                   entry does not exist or is a directory
     * @throws \RuntimeException when the archive cannot be opened
     */
    public function openEntry(string $archivePath, string $entryPath): array
    {
        $entryPath = $this->normalizeZipPath($entryPath);
        if ('' === $entryPath) {
            throw new \InvalidArgumentException('An entry path is required.');
        }

        $archive = $this->openArchive($archivePath);

        $index = $this->findEntryIndex($archive, $entryPath);
        if (null === $index) {
            $archive->close();
            throw new \InvalidArgumentException('ZIP entry not found.');
        }

        return ['archive' => $archive, 'index' => $index, 'path' => $entryPath];
    }

    /**
     * Returns a readable stream for an archive entry. The archive must
     * stay open while the stream is consumed.
     *
     * @param \ZipArchive $archive opened archive
     * @param int $index entry index from openEntry()/statIndex()
     * @return resource|false stream resource or false on failure
     */
    public function getEntryStream(\ZipArchive $archive, int $index)
    {
        $stat = $archive->statIndex($index);
        if (false === $stat) {
            return false;
        }

        return $archive->getStream((string) $stat['name']);
    }

    /**
     * Reads up to $maxBytes of an archive entry and reports whether the
     * entry was truncated.
     *
     * @param \ZipArchive $archive opened archive
     * @param int $index entry index from openEntry()/statIndex()
     * @param int $maxBytes maximum number of bytes to read
     * @return array{0: string, 1: bool} content and truncation flag
     * @throws \RuntimeException when the entry stream cannot be opened
     */
    public function readEntryText(\ZipArchive $archive, int $index, int $maxBytes): array
    {
        $stream = $this->getEntryStream($archive, $index);
        if (false === $stream) {
            throw new \RuntimeException('Cannot read ZIP entry.');
        }

        $content = (string) fread($stream, $maxBytes);
        $extra = fread($stream, 1);
        $truncated = false !== $extra && '' !== $extra;
        fclose($stream);

        return [$content, $truncated];
    }

    /**
     * Returns the MIME type for an entry based on its extension, with
     * application/octet-stream as fallback.
     *
     * @param string $filename entry path or name inside the archive
     * @return string MIME type
     */
    public function mimeTypeFor(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return self::ENTRY_MIME_TYPES[$extension] ?? 'application/octet-stream';
    }

    /**
     * Normalizes an archive-internal path: converts backslashes,
     * collapses duplicate slashes and rejects absolute paths and
     * ".." segments.
     *
     * @param string $zipPath
     * @return string normalized path without leading/trailing slashes
     * @throws \InvalidArgumentException
     */
    public function normalizeZipPath(string $zipPath): string
    {
        $zipPath = trim($zipPath);
        if ('' === $zipPath) {
            return '';
        }

        if ('/' === $zipPath[0] || '\\' === $zipPath[0]) {
            throw new \InvalidArgumentException('Absolute ZIP paths are not allowed.');
        }

        $zipPath = str_replace('\\', '/', $zipPath);
        $zipPath = trim($zipPath, '/');
        $zipPath = (string) preg_replace('#/+#', '/', $zipPath);

        foreach (explode('/', $zipPath) as $segment) {
            if ('..' === $segment) {
                throw new \InvalidArgumentException('Parent traversal is not allowed in ZIP paths.');
            }
        }

        return $zipPath;
    }

    /**
     * Opens an archive read-only.
     *
     * @param string $archivePath
     * @return \ZipArchive
     * @throws \RuntimeException
     */
    private function openArchive(string $archivePath): \ZipArchive
    {
        $archive = new \ZipArchive();
        if (true !== $archive->open($archivePath, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('Cannot open ZIP archive.');
        }

        return $archive;
    }

    /**
     * Finds the index of a file entry by its normalized path.
     * Directory entries (names ending in "/") never match, so
     * directories are not valid preview entries.
     *
     * @param \ZipArchive $archive opened archive
     * @param string $entryPath normalized entry path
     * @return int|null entry index or null when not found
     */
    private function findEntryIndex(\ZipArchive $archive, string $entryPath): ?int
    {
        $entryCount = $archive->numFiles;
        for ($i = 0; $i < $entryCount; $i++) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                continue;
            }

            $name = str_replace('\\', '/', (string) $stat['name']);
            if ('' !== $name && '/' === substr($name, -1)) {
                continue;
            }

            if ($name === $entryPath) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Resolves the preview type for a file inside the archive. Nested
     * .zip entries are never previewable (no recursion), so they get
     * null here just like unsupported types.
     *
     * @param string $name entry name or path
     * @return string|null preview type or null when not previewable
     */
    private function entryPreviewType(string $name): ?string
    {
        $previewType = $this->previewTypeResolver->resolve($name);
        if (PreviewTypeResolver::TYPE_ZIP === $previewType) {
            return null;
        }

        return $previewType;
    }

    /**
     * @param \ZipArchive $archive opened archive
     * @param string $zipPath normalized directory inside the archive
     * @return array directory listing, see getDirectoryListing()
     */
    private function buildListing(\ZipArchive $archive, string $zipPath): array
    {
        $prefix = '' === $zipPath ? '' : $zipPath . '/';
        $directories = [];
        $files = [];
        $filesTotal = 0;

        $entryCount = $archive->numFiles;
        for ($i = 0; $i < $entryCount; $i++) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                continue;
            }

            $name = str_replace('\\', '/', (string) $stat['name']);
            if ('' !== $prefix && 0 !== strpos($name, $prefix)) {
                continue;
            }

            $rest = substr($name, strlen($prefix));
            if ('' === $rest) {
                continue;
            }

            // anything below the next slash is a subdirectory; this also
            // covers implicit directories that have no explicit entry
            $slashPosition = strpos($rest, '/');
            if (false !== $slashPosition) {
                $directoryName = substr($rest, 0, $slashPosition);
                if ('' !== $directoryName && '.' !== $directoryName && '..' !== $directoryName) {
                    $directories[$directoryName] = '' === $prefix
                        ? $directoryName
                        : substr($prefix, 0, -1) . '/' . $directoryName;
                }
                continue;
            }

            // skip explicit directory entries (trailing slash was stripped
            // above only for names ending exactly at the prefix boundary)
            if ('' !== $name && '/' === substr($name, -1)) {
                continue;
            }

            $filesTotal++;
            $files[] = [
                'name' => $rest,
                'path' => $prefix . $rest,
                'size' => (int) $stat['size'],
                'modified' => (int) $stat['mtime'],
                'preview_type' => $this->entryPreviewType($rest),
            ];
        }

        $directoryList = [];
        foreach ($directories as $name => $path) {
            $directoryList[] = ['name' => $name, 'path' => $path];
        }
        usort($directoryList, function (array $a, array $b): int {
            return strnatcasecmp($a['name'], $b['name']);
        });

        usort($files, function (array $a, array $b): int {
            return strnatcasecmp($a['name'], $b['name']);
        });

        $parent = null;
        if ('' !== $zipPath) {
            $slashPosition = strrpos($zipPath, '/');
            $parent = false === $slashPosition ? '' : substr($zipPath, 0, $slashPosition);
        }

        return [
            'path' => $zipPath,
            'parent' => $parent,
            'directories' => $directoryList,
            'directories_total' => count($directoryList),
            'files' => $files,
            'files_total' => $filesTotal,
        ];
    }
}
