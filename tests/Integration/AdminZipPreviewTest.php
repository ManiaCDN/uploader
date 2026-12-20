<?php

namespace App\Tests\Integration;

use ZipArchive;

class AdminZipPreviewTest extends IntegrationTestCase
{
    private const ARCHIVE = 'testuser/archive.zip';
    private const IMPLICIT_ARCHIVE = 'testuser/implicit.zip';
    private const CORRUPT_ARCHIVE = 'testuser/broken.zip';
    private const PLAIN_FILE = 'testuser/notes.txt';
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        // ZipArchive requires a real filesystem path; vfsStream is not supported
        $this->tempDir = sys_get_temp_dir() . '/uploader_zip_test_' . uniqid('', true);
        mkdir($this->tempDir . '/testuser', 0777, true);

        $_ENV['UPLOAD_DIR'] = $this->tempDir;
        $this->blockedFilesPath = $this->tempDir . '/blocked_files.txt';
        $_ENV['BLOCKED_FILES_LIST'] = $this->blockedFilesPath;

        // root: explicit dirs docs/ and src/, files of every preview kind
        $rootFiles = [];
        for ($i = 1; $i <= 8; $i++) {
            $rootFiles[sprintf('f%02d.txt', $i)] = 'content ' . $i;
        }
        $rootFiles += [
            'readme.md' => '# archive',
            'pic.png' => base64_decode(self::PNG_BASE64),
            'clip.mp4' => 'fake mp4 bytes',
            'song.mp3' => 'fake mp3 bytes',
            'page.html' => '<script>alert("x")</script><b>bold</b>',
            'long.txt' => str_repeat('a', 300000),
            'model.gbx' => 'fake gbx content',
            'nested.zip' => 'PK not really a zip',
        ];

        $this->createZip(self::ARCHIVE, $rootFiles + [
            'docs/readme.txt' => 'docs readme',
            'docs/guide.txt' => 'docs guide',
            'docs/deep/nested.txt' => 'nested',
            'src/main.php' => '<?php echo 1;',
        ], ['docs', 'docs/deep', 'src', 'empty']);

        // directories only exist implicitly through file paths
        $this->createZip(self::IMPLICIT_ARCHIVE, [
            'sub/deep/file.txt' => 'deep file',
            'top.txt' => 'top level',
        ]);

        file_put_contents($this->tempDir . '/' . self::CORRUPT_ARCHIVE, 'this is not a zip archive');
        file_put_contents($this->tempDir . '/' . self::PLAIN_FILE, 'plain text file');

        file_put_contents($this->blockedFilesPath, implode("\n", [
            self::ARCHIVE,
            self::IMPLICIT_ARCHIVE,
            self::CORRUPT_ARCHIVE,
            self::PLAIN_FILE,
        ]));
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function testZipFileGetsPreviewLink()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review');
        $this->assertResponseIsSuccessful();

        foreach ([self::ARCHIVE, self::IMPLICIT_ARCHIVE, self::CORRUPT_ARCHIVE] as $file) {
            $this->assertSelectorExists(
                sprintf('a[href*="preview?file="][href*="%s"]', urlencode($file)),
                'Missing preview link for ' . $file
            );
        }
    }

    public function testZipPreviewListsRootEntries()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::ARCHIVE]);

        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();

        // directories are listed before files
        $this->assertLessThan(
            strpos($content, 'f01.txt'),
            strpos($content, 'zip_path=docs'),
            'Directory links must appear before file rows'
        );

        // explicit directories show up as navigable links
        foreach (['docs', 'src', 'empty'] as $dir) {
            $this->assertStringContainsString('zip_path=' . $dir, $content);
        }

        // all files are listed, there is no limit anymore
        $this->assertStringContainsString('f08.txt', $content);
        $this->assertStringNotContainsString('Showing', $content);
        $this->assertStringNotContainsString('name="limit"', $content);

        // supported files link to the entry preview, unsupported ones do not
        foreach (['f01.txt', 'readme.md', 'pic.png', 'clip.mp4', 'song.mp3', 'page.html', 'long.txt'] as $name) {
            $this->assertStringContainsString('entry=' . $name, $content, 'Missing entry link for ' . $name);
        }
        $this->assertStringNotContainsString('entry=model.gbx', $content);
        $this->assertStringNotContainsString('entry=nested.zip', $content);
        $this->assertStringContainsString('model.gbx', $content);
        $this->assertStringContainsString('nested.zip', $content);

        // human-readable sizes are rendered
        $this->assertStringContainsString(' B', $content);
    }

    public function testZipPreviewSubdirectoryNavigation()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => 'docs',
        ]);

        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();

        // docs contains guide.txt, readme.txt and the deep/ directory
        $this->assertStringContainsString('guide.txt', $content);
        $this->assertStringContainsString('readme.txt', $content);
        $this->assertStringContainsString('entry=docs/guide.txt', $content);
        $this->assertStringContainsString('zip_path=docs/deep', $content);
        $this->assertStringNotContainsString('f01.txt', $content);

        // parent link navigates back to the archive root
        $this->assertSelectorExists('a:contains("../")');

        // nested directory navigation keeps working
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => 'docs/deep',
        ]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('nested.txt', $content);
        $this->assertStringContainsString('entry=docs/deep/nested.txt', $content);
    }

    public function testZipPreviewHandlesImplicitDirectories()
    {
        $this->givenLoggedInAdminuser();

        // root shows implicit dir "sub" and file "top.txt"
        $this->client->request('GET', '/admin/review/preview', ['file' => self::IMPLICIT_ARCHIVE]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('zip_path=sub', $content);
        $this->assertStringContainsString('top.txt', $content);

        // "sub" only exists implicitly; "deep" is nested inside it
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::IMPLICIT_ARCHIVE,
            'zip_path' => 'sub',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('zip_path=sub/deep', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::IMPLICIT_ARCHIVE,
            'zip_path' => 'sub/deep',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('file.txt', $this->client->getResponse()->getContent());
    }

    public function testZipPreviewEmptyDirectory()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => 'empty',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('This directory is empty', $this->client->getResponse()->getContent());
    }

    public function testZipEntryPreviewRendersImage()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'pic.png',
        ]);

        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();

        // heading shows archive and entry, image uses the entry asset url
        $this->assertStringContainsString(self::ARCHIVE, $content);
        $this->assertStringContainsString('pic.png', $content);
        $this->assertSelectorExists('img[src*="entry=pic.png"]');
    }

    public function testZipEntryPreviewRendersVideoAndAudio()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'clip.mp4',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('video[src*="entry=clip.mp4"]');

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'song.mp3',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('audio[src*="entry=song.mp3"]');
    }

    public function testZipEntryAssetStreamsBytesWithSecurityHeaders()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview/asset', [
            'file' => self::ARCHIVE,
            'entry' => 'pic.png',
        ]);

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        // BinaryFileResponse::getContent() is false; the KernelBrowser buffers
        // the file body into the internal response instead
        $this->assertSame(base64_decode(self::PNG_BASE64), $this->client->getInternalResponse()->getContent());
        $this->assertStringStartsWith('image/png', $response->headers->get('content-type'));
        $this->assertStringContainsString('inline', $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
        $this->assertStringContainsString('no-store', $response->headers->get('cache-control'));
        $this->assertStringContainsString('private', $response->headers->get('cache-control'));
    }

    public function testZipEntryAssetStreamsNestedPath()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview/asset', [
            'file' => self::ARCHIVE,
            'entry' => 'docs/guide.txt',
        ]);

        $this->assertResponseIsSuccessful();
        // text entries are still served as assets with a fallback MIME type
        $this->assertSame('docs guide', $this->client->getInternalResponse()->getContent());
    }

    public function testZipEntryPreviewRendersEscapedTruncatedText()
    {
        $this->givenLoggedInAdminuser();

        // html entry is escaped like a regular text preview
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'page.html',
        ]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<script>alert', $content);
        $this->assertStringContainsString('&lt;script&gt;', $content);
        $this->assertSelectorExists('pre');

        // oversized text entry is truncated at 256 KiB
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'long.txt',
        ]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('File truncated', $content);
        $this->assertLessThan(300000, strlen($content));
    }

    public function testZipEntryPreviewRejectsUnsupportedType()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'model.gbx',
        ]);
    }

    public function testZipEntryPreviewRejectsNestedZip()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'nested.zip',
        ]);
    }

    public function testZipEntryPreviewRejectsMissingEntry()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'does/not/exist.txt',
        ]);
    }

    public function testZipEntryPreviewRejectsDirectory()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'docs',
        ]);
    }

    public function testZipEntryPreviewRejectsParentTraversal()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => '../outside.txt',
        ]);
    }

    public function testZipEntryPreviewRejectsAbsolutePath()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => '/etc/passwd.txt',
        ]);
    }

    public function testZipEntryPreviewRejectsNonZipOuterFile()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::PLAIN_FILE,
            'entry' => 'whatever.txt',
        ]);
    }

    public function testZipEntryAssetRejectsUnsupportedAndNestedZip()
    {
        $this->givenLoggedInAdminuser();

        foreach (['model.gbx', 'nested.zip'] as $entry) {
            try {
                $this->client->request('GET', '/admin/review/preview/asset', [
                    'file' => self::ARCHIVE,
                    'entry' => $entry,
                ]);
                $this->fail('Expected NotFoundHttpException for entry ' . $entry);
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
                // expected
            }
        }

        $this->addToAssertionCount(1);
    }

    public function testZipAssetWithoutEntryIsRejected()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::ARCHIVE]);
    }

    public function testZipEntryAssetForbiddenForNonAdmin()
    {
        $this->givenLoggedInUser();

        // test env has no error controller, so the exception is rethrown
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

        $this->client->request('GET', '/admin/review/preview/asset', [
            'file' => self::ARCHIVE,
            'entry' => 'pic.png',
        ]);
    }

    public function testZipPreviewRejectsParentTraversal()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => '../outside',
        ]);
    }

    public function testZipPreviewRejectsAbsoluteZipPath()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => '/etc/passwd',
        ]);
    }

    public function testZipPreviewRejectsCorruptArchive()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => self::CORRUPT_ARCHIVE]);
    }

    public function testZipPreviewForbiddenForNonAdmin()
    {
        $this->givenLoggedInUser();

        // test env has no error controller, so the exception is rethrown
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => self::ARCHIVE]);
    }

    /**
     * Creates a real ZIP archive below the temp upload dir.
     *
     * @param string $relativePath path relative to UPLOAD_DIR
     * @param array<string, string> $files entry name => content
     * @param string[] $directories explicit directory entries
     */
    private function createZip(string $relativePath, array $files, array $directories = []): void
    {
        $archive = new ZipArchive();
        $archive->open($this->tempDir . '/' . $relativePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($directories as $directory) {
            $archive->addEmptyDir($directory);
        }
        foreach ($files as $name => $content) {
            $archive->addFromString($name, $content);
        }

        $archive->close();
    }
}
