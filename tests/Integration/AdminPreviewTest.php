<?php

namespace App\Tests\Integration;

class AdminPreviewTest extends IntegrationTestCase
{
    private const IMAGE_FILE = 'testuser/pic.png';
    private const VIDEO_FILE = 'testuser/clip.mp4';
    private const AUDIO_FILE = 'testuser/song.mp3';
    private const TEXT_FILE = 'testuser/script.js';
    private const HTML_FILE = 'testuser/page.html';
    private const UNSUPPORTED_FILE = 'testuser/model.gbx';

    protected function setUp(): void
    {
        parent::setUp();

        $this->givenUploadedFiles([
            'testuser' => [
                'pic.png' => 'fake png content',
                'clip.mp4' => 'fake mp4 content',
                'song.mp3' => 'fake mp3 content',
                'script.js' => '<script>alert("x")</script>' . str_repeat('a', 300000),
                'page.html' => '<b>bold</b>',
                'model.gbx' => 'fake gbx content',
            ],
        ]);

        file_put_contents($this->blockedFilesPath, implode("\n", [
            self::IMAGE_FILE,
            self::VIDEO_FILE,
            self::AUDIO_FILE,
            self::TEXT_FILE,
            self::HTML_FILE,
            self::UNSUPPORTED_FILE,
        ]));
    }

    public function testPreviewColumnOnlyForSupportedTypesAndBeforeDownload()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review');
        $this->assertResponseIsSuccessful();

        // Preview column sits between Delete and Download
        $headers = $this->client->getCrawler()->filter('table thead th')->each(
            fn ($node) => trim($node->text())
        );
        $this->assertSame(
            ['Name', 'Size', 'Approved', 'Delete', 'Preview', 'Download'],
            $headers
        );

        // supported files get a preview link, unsupported does not
        $previewLinks = $this->client->getCrawler()->filter('a[href*="/admin/review/preview?file="]');
        $this->assertCount(5, $previewLinks);

        foreach ([self::IMAGE_FILE, self::VIDEO_FILE, self::AUDIO_FILE, self::TEXT_FILE, self::HTML_FILE] as $file) {
            $this->assertSelectorExists(
                sprintf('a[href*="preview?file="][href*="%s"]', urlencode($file)),
                'Missing preview link for ' . $file
            );
        }
        $this->assertSelectorNotExists(
            sprintf('a[href*="preview?file="][href*="%s"]', urlencode(self::UNSUPPORTED_FILE)),
            'Unsupported file must not get a preview link'
        );

        // preview links stay in the same tab so review state can be restored
        $link = $previewLinks->first();
        $this->assertNull($link->attr('target'));
        $this->assertNull($link->attr('rel'));
    }

    public function testPreviewPageRendersImage()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::IMAGE_FILE]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('img[src*="/admin/review/preview/asset"]');
    }

    public function testPreviewPageRendersVideo()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::VIDEO_FILE]);

        $this->assertResponseIsSuccessful();
        $video = $this->client->getCrawler()->filter('video');
        $this->assertCount(1, $video);
        $this->assertTrue($video->attr('controls') !== null);
        $this->assertSame('metadata', $video->attr('preload'));
        $this->assertStringContainsString('playsinline', $this->client->getResponse()->getContent());
    }

    public function testPreviewPageRendersAudio()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::AUDIO_FILE]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('audio[controls]');
    }

    public function testPreviewPageRendersEscapedTruncatedText()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview', ['file' => self::TEXT_FILE]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('pre');

        $content = $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<script>alert', $content, 'HTML must be escaped');
        $this->assertStringContainsString('&lt;script&gt;', $content);
        $this->assertStringContainsString('File truncated', $content);
        $this->assertLessThan(300000, strlen($content));
    }

    public function testPreviewPageRejectsUnsupportedType()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => self::UNSUPPORTED_FILE]);
    }

    public function testPreviewPageRejectsMissingFileParam()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview');
    }

    public function testPreviewPageRejectsNonexistentFile()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => 'testuser/nope.png']);
    }

    public function testPreviewPageRejectsPathTraversal()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => '../../../etc/passwd.png']);
    }

    public function testPreviewPageForbiddenForNonAdmin()
    {
        $this->givenLoggedInUser();

        // test env has no error controller, so the exception is rethrown
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

        $this->client->request('GET', '/admin/review/preview', ['file' => self::IMAGE_FILE]);
    }

    public function testAssetServesInlineContentWithSecurityHeaders()
    {
        $this->givenLoggedInAdminuser();

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::IMAGE_FILE]);

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        // BinaryFileResponse::getContent() is false, the file is sent separately
        $this->assertSame(
            'fake png content',
            file_get_contents($response->getFile()->getPathname())
        );
        $this->assertStringContainsString('inline', $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
        $this->assertStringContainsString('no-store', $response->headers->get('cache-control'));
        $this->assertStringContainsString('private', $response->headers->get('cache-control'));
    }

    public function testAssetRejectsUnsupportedType()
    {
        $this->givenLoggedInAdminuser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::UNSUPPORTED_FILE]);
    }

    public function testAssetForbiddenForNonAdmin()
    {
        $this->givenLoggedInUser();

        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

        $this->client->request('GET', '/admin/review/preview/asset', ['file' => self::IMAGE_FILE]);
    }
}
