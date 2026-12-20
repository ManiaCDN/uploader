<?php

namespace App\Tests\Integration;

use ZipArchive;

class AdminZipPreviewTest extends IntegrationTestCase
{
    private const ARCHIVE = 'testuser/archive.zip';
    private const IMPLICIT_ARCHIVE = 'testuser/implicit.zip';
    private const CORRUPT_ARCHIVE = 'testuser/broken.zip';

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

        // root: explicit dirs docs/ and src/, 9 files (8 numbered + readme.md)
        $rootFiles = [];
        for ($i = 1; $i <= 8; $i++) {
            $rootFiles[sprintf('f%02d.txt', $i)] = 'content ' . $i;
        }
        $rootFiles['readme.md'] = '# archive';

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

        file_put_contents($this->blockedFilesPath, implode("\n", [
            self::ARCHIVE,
            self::IMPLICIT_ARCHIVE,
            self::CORRUPT_ARCHIVE,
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

        // default limit of 5 files with truncation notice
        $this->assertStringContainsString('f05.txt', $content);
        $this->assertStringNotContainsString('f06.txt', $content);
        $this->assertStringContainsString('Showing 5 of 9 files', $content);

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
        $this->assertStringContainsString('zip_path=docs/deep', $content);
        $this->assertStringNotContainsString('f01.txt', $content);

        // parent link navigates back to the archive root
        $this->assertSelectorExists('a:contains("../")');

        // nested directory navigation keeps working
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => 'docs/deep',
            'limit' => 5,
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('nested.txt', $this->client->getResponse()->getContent());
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

    public function testZipPreviewLimitParameter()
    {
        $this->givenLoggedInAdminuser();

        // explicit limit shows all 9 root files
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'limit' => 100,
        ]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('f08.txt', $content);
        $this->assertStringNotContainsString('Showing 5 of 9 files', $content);

        // small limit truncates again
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'limit' => 2,
        ]);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Showing 2 of 9 files', $content);
        $this->assertStringNotContainsString('f03.txt', $content);

        // out-of-range limits are clamped to 1..100
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'limit' => 0,
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Showing 1 of 9 files', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'limit' => 'abc',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Showing 5 of 9 files', $this->client->getResponse()->getContent());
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
