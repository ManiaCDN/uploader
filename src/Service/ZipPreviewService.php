<?php
/**
 * Read-only ZIP archive index for the admin file preview.
 *
 * Lists the entries of a single directory inside an archive without
 * extracting anything. The listing is computed per request and is
 * never cached.
 */

namespace App\Service;

class ZipPreviewService
{
    public const DEFAULT_LIMIT = 5;
    public const MAX_LIMIT = 100;

    /**
     * Returns the directory listing for $zipPath inside the archive at
     * $archivePath.
     *
     * @param string $archivePath absolute path of the .zip file
     * @param string $zipPath directory inside the archive ('' for the root)
     * @param int $limit maximum number of files returned
     * @return array{
     *     path: string,
     *     parent: string|null,
     *     directories: array<int, array{name: string, path: string}>,
     *     directories_total: int,
     *     files: array<int, array{name: string, size: int, modified: int}>,
     *     files_total: int,
     *     files_shown: int,
     *     has_more: bool,
     *     limit: int
     * }
     * @throws \InvalidArgumentException when $zipPath is not a safe archive path
     * @throws \RuntimeException when the archive cannot be opened
     */
    public function getDirectoryListing(string $archivePath, string $zipPath, int $limit): array
    {
        $zipPath = $this->normalizeZipPath($zipPath);

        $archive = new \ZipArchive();
        if (true !== $archive->open($archivePath, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('Cannot open ZIP archive.');
        }

        try {
            return $this->buildListing($archive, $zipPath, $limit);
        } finally {
            $archive->close();
        }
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
    private function normalizeZipPath(string $zipPath): string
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
     * @param \ZipArchive $archive opened archive
     * @param string $zipPath normalized directory inside the archive
     * @param int $limit maximum number of files returned
     * @return array directory listing, see getDirectoryListing()
     */
    private function buildListing(\ZipArchive $archive, string $zipPath, int $limit): array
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

            $filesTotal++;
            $files[] = [
                'name' => $rest,
                'size' => (int) $stat['size'],
                'modified' => (int) $stat['mtime'],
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

        $shownFiles = array_slice($files, 0, $limit);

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
            'files' => $shownFiles,
            'files_total' => $filesTotal,
            'files_shown' => count($shownFiles),
            'has_more' => $filesTotal > count($shownFiles),
            'limit' => $limit,
        ];
    }
}
