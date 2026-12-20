<?php
/**
 * Converts image formats that browsers cannot display natively into
 * PNG, entirely in memory. Currently covers DDS via Imagick; the
 * conversion happens per request and results are never cached.
 */

namespace App\Service;

class ImagePreviewConverter
{
    private const CONVERTIBLE_EXTENSIONS = ['dds'];

    /**
     * Whether the file name has an extension that needs conversion
     * before it can be shown as an image preview.
     *
     * @param string $filename file name or path, only the extension matters
     * @return bool
     */
    public function supportsConversion(string $filename): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, self::CONVERTIBLE_EXTENSIONS, true);
    }

    /**
     * Converts the image stored at $filePath to a PNG blob.
     *
     * @param string $filePath absolute path of the source image
     * @return string PNG image data
     * @throws \RuntimeException when Imagick is unavailable or the
     *                            image cannot be decoded
     */
    public function convertToPng(string $filePath): string
    {
        if (!extension_loaded('imagick')) {
            throw new \RuntimeException('The imagick extension is required for image preview conversion.');
        }

        $imagick = new \Imagick();
        try {
            $imagick->readImage($filePath);
            $imagick->setImageFormat('png');

            return $imagick->getImageBlob();
        } catch (\ImagickException $e) {
            throw new \RuntimeException('Cannot convert image for preview.', 0, $e);
        } finally {
            $imagick->clear();
        }
    }
}
