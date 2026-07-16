<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Types MIME des formats ebook (§6.7) : mimetype() ne connaît pas nativement .fb2/.cbz/.cbr/.mobi.
 */
final class MimeTypes
{
    private const array MAP = [
        'EPUB' => 'application/epub+zip',
        'KEPUB' => 'application/epub+zip',
        'PDF' => 'application/pdf',
        'MOBI' => 'application/x-mobipocket-ebook',
        'AZW' => 'application/vnd.amazon.ebook',
        'AZW3' => 'application/vnd.amazon.ebook',
        'FB2' => 'application/x-fictionbook+xml',
        'TXT' => 'text/plain',
        'CBZ' => 'application/vnd.comicbook+zip',
        'CBT' => 'application/x-cbt',
        'CBR' => 'application/vnd.comicbook-rar',
        'CB7' => 'application/x-cb7',
        'DOCX' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'RTF' => 'application/rtf',
        'MP3' => 'audio/mpeg',
        'M4A' => 'audio/mp4',
        'M4B' => 'audio/mp4',
        'OGG' => 'audio/ogg',
        'FLAC' => 'audio/flac',
    ];

    public static function forExtension(string $format): string
    {
        return self::MAP[strtoupper($format)] ?? 'application/octet-stream';
    }
}
