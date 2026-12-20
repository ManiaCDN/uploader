<?php
/**
 * Audio metadata extraction and MUX -> OGG conversion for the admin
 * file preview. Tags and tech info are normalized via getID3;
 * conversion happens per request and results are never cached.
 */

namespace App\Service;

class AudioPreviewService
{
    private const CONVERTIBLE_EXTENSIONS = ['mux'];

    /**
     * Whether the file name has an extension that must be converted
     * before it can be played in the browser.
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
     * Converts a MUX file to OGG. The whole source is read into memory,
     * which is acceptable because MUX files are small.
     *
     * @param string $filePath absolute path of the .mux file
     * @return string OGG file data
     * @throws \RuntimeException when the file cannot be read or converted
     */
    public function convertToOgg(string $filePath): string
    {
        $contents = @file_get_contents($filePath);
        if (false === $contents) {
            throw new \RuntimeException('Cannot read MUX file.');
        }

        try {
            return (new \askuri\MuxConvert\MuxConvert($contents))->mux2ogg();
        } catch (\Exception $e) {
            throw new \RuntimeException('Cannot convert MUX file.', 0, $e);
        }
    }

    /**
     * Extracts normalized tags and tech info for an audio file on disk.
     * MUX files are converted to OGG before analysis.
     *
     * @param string $absolutePath absolute path of the audio file
     * @return array<string, string> label => display value, empty when
     *         nothing could be determined
     * @throws \RuntimeException when analysis fails
     */
    public function getFileMetadata(string $absolutePath): array
    {
        if ($this->supportsConversion($absolutePath)) {
            return $this->analyzeBlob($this->convertToOgg($absolutePath));
        }

        $getID3 = new \getID3();
        $info = $getID3->analyze($absolutePath);
        $this->throwOnAnalysisError($info, 'audio file');

        return $this->normalize($info);
    }

    /**
     * Extracts normalized tags and tech info from a readable stream
     * (for example a ZIP entry). The stream is copied to a php://temp
     * stream first because getID3 needs a seekable resource; MUX
     * entries are converted to OGG before analysis.
     *
     * The source stream is closed by this method.
     *
     * @param resource $stream readable stream of the audio data
     * @param string $filename file name used for format detection
     * @return array<string, string> label => display value
     * @throws \RuntimeException when analysis fails
     */
    public function getStreamMetadata($stream, string $filename): array
    {
        $temp = fopen('php://temp', 'rb+');
        if (false === $temp) {
            fclose($stream);
            throw new \RuntimeException('Cannot create temporary stream for audio analysis.');
        }

        stream_copy_to_stream($stream, $temp);
        fclose($stream);
        rewind($temp);

        if ($this->supportsConversion($filename)) {
            $contents = stream_get_contents($temp);
            fclose($temp);
            if (false === $contents) {
                throw new \RuntimeException('Cannot read MUX stream.');
            }

            try {
                $ogg = (new \askuri\MuxConvert\MuxConvert($contents))->mux2ogg();
            } catch (\Exception $e) {
                throw new \RuntimeException('Cannot convert MUX stream.', 0, $e);
            }

            return $this->analyzeBlob($ogg);
        }

        $getID3 = new \getID3();
        // analyze() closes the passed stream itself; the size must be
        // passed explicitly because filesize() cannot stat a stream
        $info = $getID3->analyze($filename, $this->streamSize($temp), '', $temp);
        $this->throwOnAnalysisError($info, 'audio stream');

        return $this->normalize($info);
    }

    /**
     * Analyzes an in-memory audio blob via a php://temp stream.
     *
     * @param string $data audio file data
     * @return array<string, string> label => display value
     * @throws \RuntimeException when analysis fails
     */
    private function analyzeBlob(string $data): array
    {
        $temp = fopen('php://temp', 'rb+');
        if (false === $temp) {
            throw new \RuntimeException('Cannot create temporary stream for audio analysis.');
        }

        fwrite($temp, $data);
        rewind($temp);

        $getID3 = new \getID3();
        // analyze() closes the passed stream itself; the size must be
        // passed explicitly because filesize() cannot stat a stream
        $info = $getID3->analyze('audio.bin', strlen($data), 'audio.ogg', $temp);
        $this->throwOnAnalysisError($info, 'converted audio');

        return $this->normalize($info);
    }

    /**
     * Returns the size of a stream via fstat, or null when unknown.
     *
     * @param resource $stream
     * @return int|null
     */
    private function streamSize($stream): ?int
    {
        $stat = fstat($stream);

        return is_array($stat) ? (int) $stat['size'] : null;
    }

    /**
     * Throws when a getID3 result contains errors. The error member is
     * always an array and stays empty on success.
     *
     * @param array $info raw getID3 info array
     * @param string $what description used in the exception message
     * @throws \RuntimeException
     */
    private function throwOnAnalysisError(array $info, string $what): void
    {
        if (!empty($info['error'])) {
            throw new \RuntimeException(
                'Cannot analyze ' . $what . ': ' . implode('; ', $info['error'])
            );
        }
    }

    /**
     * Normalizes a raw getID3 result into display-ready label/value
     * pairs. Only non-empty values are returned.
     *
     * @param array $info raw getID3 info array
     * @return array<string, string>
     */
    private function normalize(array $info): array
    {
        $rows = [];

        $fields = [
            'Title' => ['title'],
            'Artist' => ['artist'],
            'Album' => ['album'],
            'Genre' => ['genre'],
            'Year' => ['year', 'date'],
            'Track' => ['track', 'track_number'],
            'Composer' => ['composer'],
            'Comment' => ['comment'],
        ];
        foreach ($fields as $label => $names) {
            $value = $this->tagValue($info, $names);
            if (null !== $value && '' !== $value) {
                if ('Year' === $label && 1 === preg_match('/^(\d{4})/', $value, $m)) {
                    $value = $m[1];
                }
                $rows[$label] = $value;
            }
        }

        $duration = isset($info['playtime_seconds']) ? (float) $info['playtime_seconds'] : null;
        if (null !== $duration && $duration > 0) {
            $rows['Duration'] = $this->formatDuration($duration);
        }

        $bitrate = $info['bitrate'] ?? ($info['audio']['bitrate'] ?? null);
        if (is_numeric($bitrate) && $bitrate > 0) {
            $rows['Bitrate'] = round($bitrate / 1000) . ' kbps';
        }

        $sampleRate = $info['audio']['sample_rate'] ?? null;
        if (is_numeric($sampleRate) && $sampleRate > 0) {
            $rows['Sample rate'] = $sampleRate . ' Hz';
        }

        $channels = $info['audio']['channels'] ?? null;
        if (is_numeric($channels) && $channels > 0) {
            $rows['Channels'] = $channels . ($channels == 1 ? ' channel' : ' channels');
        }

        $codec = $info['audio']['codec'] ?? ($info['audio']['dataformat'] ?? null);
        if (is_string($codec) && '' !== $codec) {
            $rows['Codec'] = $codec;
        }

        return $rows;
    }

    /**
     * Returns the first non-empty tag value for the given field names,
     * searching all tag groups (id3v1, id3v2, vorbiscomment, ...).
     *
     * @param array $info raw getID3 info array
     * @param string[] $names tag field names to try in order
     * @return string|null
     */
    private function tagValue(array $info, array $names): ?string
    {
        foreach (($info['tags'] ?? []) as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($names as $name) {
                if (!isset($group[$name])) {
                    continue;
                }
                $value = is_array($group[$name]) ? reset($group[$name]) : $group[$name];
                if (is_string($value) && '' !== trim($value)) {
                    return trim($value);
                }
            }
        }

        return null;
    }

    /**
     * Formats seconds as m:ss or h:mm:ss.
     *
     * @param float $seconds
     * @return string
     */
    private function formatDuration(float $seconds): string
    {
        $total = (int) round($seconds);
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = $total % 60;

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $secs)
            : sprintf('%d:%02d', $minutes, $secs);
    }
}
