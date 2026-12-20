<?php
/**
 * Maps file extensions to the preview types supported by the admin
 * file preview feature. Iteration 1 covers native browser playback
 * (images, video, audio) and an escaped text viewer; iteration 2
 * adds a ZIP index. Converted formats (dds, mux, ...) are handled
 * in later iterations.
 */

namespace App\Service;

class PreviewTypeResolver
{
    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';
    public const TYPE_AUDIO = 'audio';
    public const TYPE_TEXT = 'text';
    public const TYPE_ZIP = 'zip';

    private const EXTENSION_MAP = [
        // native images; dds is converted to PNG on the fly by
        // ImagePreviewConverter when the asset is requested
        'jpg' => self::TYPE_IMAGE,
        'dds' => self::TYPE_IMAGE,
        'jpeg' => self::TYPE_IMAGE,
        'png' => self::TYPE_IMAGE,
        'gif' => self::TYPE_IMAGE,
        'webp' => self::TYPE_IMAGE,
        'svg' => self::TYPE_IMAGE,
        'ico' => self::TYPE_IMAGE,

        // native video
        'mp4' => self::TYPE_VIDEO,
        'webm' => self::TYPE_VIDEO,

        // native audio; mux is converted to OGG on the fly by
        // AudioPreviewService when the asset is requested
        'mp3' => self::TYPE_AUDIO,
        'wav' => self::TYPE_AUDIO,
        'ogg' => self::TYPE_AUDIO,
        'mux' => self::TYPE_AUDIO,

        // text-like files
        'js' => self::TYPE_TEXT,
        'json' => self::TYPE_TEXT,
        'less' => self::TYPE_TEXT,
        'txt' => self::TYPE_TEXT,
        'html' => self::TYPE_TEXT,
        'htm' => self::TYPE_TEXT,
        'css' => self::TYPE_TEXT,
        'xml' => self::TYPE_TEXT,
        'csv' => self::TYPE_TEXT,
        'md' => self::TYPE_TEXT,
        'markdown' => self::TYPE_TEXT,
        'xmp' => self::TYPE_TEXT,
        'map' => self::TYPE_TEXT,
        'loc' => self::TYPE_TEXT,
        'log' => self::TYPE_TEXT,
        'yaml' => self::TYPE_TEXT,
        'yml' => self::TYPE_TEXT,
        'ini' => self::TYPE_TEXT,
        'cfg' => self::TYPE_TEXT,
        'conf' => self::TYPE_TEXT,
        'sql' => self::TYPE_TEXT,
        'sh' => self::TYPE_TEXT,
        'bat' => self::TYPE_TEXT,
        'php' => self::TYPE_TEXT,
        'diff' => self::TYPE_TEXT,
        'patch' => self::TYPE_TEXT,

        // archives
        'zip' => self::TYPE_ZIP,
    ];

    /**
     * Resolves the preview type for a file name based on its extension.
     *
     * @param string $filename file name or path, only the extension matters
     * @return string|null one of the TYPE_* constants or null when unsupported
     */
    public function resolve(string $filename): ?string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return self::EXTENSION_MAP[$extension] ?? null;
    }
}
