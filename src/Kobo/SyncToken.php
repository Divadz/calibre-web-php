<?php

declare(strict_types=1);

namespace App\Kobo;

use DateTimeImmutable;
use Throwable;

/**
 * État de synchronisation incrémentale Kobo (cahier des charges §7.3) : sérialisé en
 * base64/JSON dans l'en-tête HTTP `x-kobo-synctoken`, à la fois lu et renvoyé à chaque appel
 * de /library/sync. Reproduit les 5 timestamps distincts du protocole d'origine ; seuls
 * booksLastModified/booksLastCreated sont réellement exploités pour l'instant (archive/
 * reading-state/tags n'ont pas encore de fonctionnalité correspondante côté application,
 * cf. §7.3 — les champs sont conservés pour la fidélité au protocole et une extension future).
 */
final class SyncToken
{
    private function __construct(
        public readonly ?DateTimeImmutable $booksLastModified,
        public readonly ?DateTimeImmutable $booksLastCreated,
        public readonly ?DateTimeImmutable $archiveLastModified,
        public readonly ?DateTimeImmutable $readingStateLastModified,
        public readonly ?DateTimeImmutable $tagsLastModified,
    ) {
    }

    public static function empty(): self
    {
        return new self(null, null, null, null, null);
    }

    /** Ne lève jamais : un en-tête absent, corrompu ou d'un format inattendu redémarre simplement une sync complète. */
    public static function decode(?string $header): self
    {
        if ($header === null || $header === '') {
            return self::empty();
        }

        $decoded = base64_decode($header, true);
        if ($decoded === false) {
            return self::empty();
        }

        try {
            $data = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return self::empty();
        }

        if (!is_array($data)) {
            return self::empty();
        }

        return new self(
            self::parseDate($data['booksLastModified'] ?? null),
            self::parseDate($data['booksLastCreated'] ?? null),
            self::parseDate($data['archiveLastModified'] ?? null),
            self::parseDate($data['readingStateLastModified'] ?? null),
            self::parseDate($data['tagsLastModified'] ?? null),
        );
    }

    public function withBooksLastModified(DateTimeImmutable $timestamp): self
    {
        return new self($timestamp, $this->booksLastCreated, $this->archiveLastModified, $this->readingStateLastModified, $this->tagsLastModified);
    }

    public function withBooksLastCreated(DateTimeImmutable $timestamp): self
    {
        return new self($this->booksLastModified, $timestamp, $this->archiveLastModified, $this->readingStateLastModified, $this->tagsLastModified);
    }

    public function encode(): string
    {
        return base64_encode(json_encode([
            'booksLastModified' => $this->booksLastModified?->format(DATE_ATOM),
            'booksLastCreated' => $this->booksLastCreated?->format(DATE_ATOM),
            'archiveLastModified' => $this->archiveLastModified?->format(DATE_ATOM),
            'readingStateLastModified' => $this->readingStateLastModified?->format(DATE_ATOM),
            'tagsLastModified' => $this->tagsLastModified?->format(DATE_ATOM),
        ], JSON_THROW_ON_ERROR));
    }

    private static function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
