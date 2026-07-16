<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Streaming disque par blocs (cahier des charges §5.7) : jamais de chargement en mémoire,
 * support des en-têtes Range (HTTP 206) pour la lecture en continu (audio/PDF/epub volumineux).
 */
final class FileResponse implements Sendable
{
    private const int CHUNK_SIZE = 8192;

    public function __construct(
        private readonly string $filePath,
        private readonly string $contentType,
        private readonly string $downloadFilename,
        private readonly bool $forceDownload = true,
        private readonly ?string $rangeHeader = null,
    ) {
    }

    /**
     * Parse un en-tête "Range: bytes=start-end" en [start, end] inclusifs, bornés à la
     * taille du fichier. Retourne null si absent ou invalide (→ réponse complète 200).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function parseRange(?string $rangeHeader, int $fileSize): ?array
    {
        if ($rangeHeader === null || $fileSize <= 0) {
            return null;
        }

        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($rangeHeader), $matches)) {
            return null;
        }

        [, $startRaw, $endRaw] = $matches;

        if ($startRaw === '' && $endRaw === '') {
            return null;
        }

        if ($startRaw === '') {
            // "bytes=-500" : les 500 derniers octets.
            $suffixLength = (int) $endRaw;
            $start = max(0, $fileSize - $suffixLength);
            $end = $fileSize - 1;
        } else {
            $start = (int) $startRaw;
            $end = $endRaw === '' ? $fileSize - 1 : min((int) $endRaw, $fileSize - 1);
        }

        if ($start < 0 || $start > $end || $start >= $fileSize) {
            return null;
        }

        return [$start, $end];
    }

    public static function contentDispositionHeader(string $filename, bool $forceDownload): string
    {
        $disposition = $forceDownload ? 'attachment' : 'inline';
        $asciiFallback = preg_replace('/[^\x20-\x7E]/u', '_', $filename) ?? $filename;

        return sprintf(
            '%s; filename="%s"; filename*=UTF-8\'\'%s',
            $disposition,
            str_replace('"', '_', $asciiFallback),
            rawurlencode($filename),
        );
    }

    public function send(): void
    {
        $fileSize = filesize($this->filePath);
        if ($fileSize === false) {
            http_response_code(404);

            return;
        }

        $range = self::parseRange($this->rangeHeader, $fileSize);

        header('Accept-Ranges: bytes');
        header('Content-Type: ' . $this->contentType);
        header('Content-Disposition: ' . self::contentDispositionHeader($this->downloadFilename, $this->forceDownload));

        [$start, $end] = $range ?? [0, $fileSize - 1];

        http_response_code($range === null ? 200 : 206);
        if ($range !== null) {
            header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        }
        header('Content-Length: ' . ($end - $start + 1));

        $this->streamRange($start, $end);
    }

    private function streamRange(int $start, int $end): void
    {
        $handle = fopen($this->filePath, 'rb');
        if ($handle === false) {
            return;
        }

        fseek($handle, $start);
        $remaining = $end - $start + 1;

        while ($remaining > 0 && !feof($handle)) {
            $toRead = min(self::CHUNK_SIZE, $remaining);
            $chunk = fread($handle, $toRead);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        }

        fclose($handle);
    }
}
