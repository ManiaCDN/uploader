<?php

namespace App\Tests\Integration;

use ZipArchive;

class AdminConvertedImagePreviewTest extends IntegrationTestCase
{
    private const DDS_FILE = 'testuser/sign.dds';
    private const CORRUPT_DDS_FILE = 'testuser/broken.dds';
    private const ARCHIVE = 'testuser/pack.zip';

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('The imagick extension is required for DDS preview tests.');
        }

        // Imagick requires a real filesystem path; vfsStream is not supported
        $this->tempDir = sys_get_temp_dir() . '/uploader_dds_test_' . uniqid('', true);
        mkdir($this->tempDir . '/testuser', 0777, true);

        $_ENV['UPLOAD_DIR'] = $this->tempDir;
        $this->blockedFilesPath = $this->tempDir . '/blocked_files.txt';
        $_ENV['BLOCKED_FILES_LIST'] = $this->blockedFilesPath;

        file_put_contents($this->tempDir . '/' . self::DDS_FILE, $this->createDds());
        file_put_contents($this->tempDir . '/' . self::CORRUPT_DDS_FILE, 'not a dds file');

        $archive = new ZipArchive();
        $archive->open($this->tempDir . '/' . self::ARCHIVE, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $archive->addFromString('textures/wall.dds', $this->createDds());
        $archive->addFromString('readme.txt', 'pack contents');
        $archive->close();

        file_put_contents($this->blockedFilesPath, implode("\n", [
            self::DDS_FILE,
            self::CORRUPT_DDS_FILE,
            self::ARCHIVE,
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

    public function testDdsFileGetsPreviewLink()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists(
            sprintf('a[href*="preview?file="][href*="%s"]', urlencode(self::DDS_FILE))
        );
    }

    public function testDdsPreviewPageRendersImage()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::DDS_FILE]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('img[src*="preview/asset"]');
    }

    public function testDdsAssetReturnsConvertedPng()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::DDS_FILE]);

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertSame('image/png', $response->headers->get('content-type'));
        $this->assertStringContainsString('inline', $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
        $this->assertStringStartsWith("\x89PNG", $response->getContent());
    }

    public function testCorruptDdsAssetIsRejected()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::CORRUPT_DDS_FILE]);
    }

    public function testDdsEntryInsideZipIsPreviewable()
    {
        $this->givenLoggedInAdminuser();

        // the zip listing links the dds entry like any other image
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'zip_path' => 'textures',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('entry=textures/wall.dds', $this->client->getResponse()->getContent());

        // the entry preview page renders an image tag
        $this->client->request('GET', '/admin/review/preview', [
            'file' => self::ARCHIVE,
            'entry' => 'textures/wall.dds',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('img[src*="entry=textures/wall.dds"]');

        // the entry asset is converted to PNG as well
        $this->client->request('GET', '/admin/review/preview/asset', [
            'file' => self::ARCHIVE,
            'entry' => 'textures/wall.dds',
        ]);
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertSame('image/png', $response->headers->get('content-type'));
        $this->assertStringStartsWith("\x89PNG", $response->getContent());
    }

    /**
     * Creates a small valid DDS file via Imagick.
     *
     * @return string DDS image data
     */
    private function createDds(): string
    {
        $imagick = new \Imagick();
        $imagick->newImage(8, 8, new \ImagickPixel('red'));
        $imagick->setImageFormat('dds');

        return $imagick->getImageBlob();
    }
}
