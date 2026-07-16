<?php

declare(strict_types=1);

namespace App\Kobo;

use App\Catalog\Book;
use App\Catalog\BookFormat;
use App\Security\CommentSanitizer;

/**
 * Traduit un Book en structures JSON attendues par le protocole Kobo Sync (cahier des charges
 * §7.3). Reconstruit à partir de la documentation communautaire du protocole (non officiel,
 * non documenté par Kobo) — structure jugée correcte mais **non validée sur un vrai appareil**
 * faute de matériel disponible au moment du portage. À confirmer/ajuster dès qu'un Kobo réel
 * est disponible pour test (cf. §9 du cahier des charges).
 */
final class KoboBookFormatter
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $koboSyncToken,
        private readonly ?CommentSanitizer $sanitizer = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function metadata(Book $book): array
    {
        return [
            'CoverImageId' => (string) $book->id,
            'CrossRevisionId' => $book->uuid,
            'CurrentDisplayPrice' => ['CurrencyCode' => 'EUR', 'TotalAmount' => 0],
            'Description' => $this->sanitizer?->toPlainText($book->comment) ?? ($book->comment ?? ''),
            'DownloadUrls' => array_map(
                fn (BookFormat $format): array => $this->downloadUrl($book, $format),
                $book->formats,
            ),
            'EntitlementId' => $book->uuid,
            'Genre' => $book->tags[0] ?? '',
            'IsEligibleForKoboLove' => false,
            'IsInternetArchive' => false,
            'IsPreOrder' => false,
            'IsSocialEnabled' => false,
            'Language' => $book->languages[0] ?? 'fr',
            'PublicationDate' => $book->pubdate?->format(DATE_ATOM),
            'Publisher' => ['Imprint' => '', 'Name' => $book->publisher ?? ''],
            'RevisionId' => $book->uuid,
            'Series' => $this->series($book),
            'Title' => $book->title,
            'WorkId' => $book->uuid,
            'Contributors' => $book->authorNames(),
            'Attribution' => implode(', ', $book->authorNames()),
            'Id' => $book->uuid,
            'IsAbridged' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function series(Book $book): ?array
    {
        if ($book->series === null) {
            return null;
        }

        return [
            'Name' => $book->series->name,
            'Number' => $book->seriesIndex,
            'NumberFloat' => $book->seriesIndex,
        ];
    }

    /**
     * Un appareil Kobo ne peut pas suivre le login/Basic Auth habituel pendant une sync :
     * le lien de téléchargement doit s'authentifier par le token déjà présent dans l'URL
     * de la requête de sync elle-même (§7.3), pas par /download/{id}/{format} (session/Basic
     * Auth classiques, cf. §5.7).
     *
     * @return array<string, mixed>
     */
    private function downloadUrl(Book $book, BookFormat $format): array
    {
        return [
            'Format' => strtoupper($format->format),
            'Size' => $format->uncompressedSize,
            'Url' => "{$this->baseUrl}/kobo/{$this->koboSyncToken}/v1/books/{$book->uuid}/download/{$format->format}",
            'Platform' => 'Generic',
        ];
    }

    /**
     * Enveloppe "entitlement" complète (BookEntitlement + BookMetadata + ReadingState),
     * telle qu'attendue dans chaque élément du tableau de réponse de /v1/library/sync.
     *
     * @return array<string, mixed>
     */
    public function entitlement(Book $book): array
    {
        $lastModified = $book->lastModified->format(DATE_ATOM);

        return [
            'BookEntitlement' => [
                'Accessibility' => 'Full',
                'ActivePeriod' => ['From' => $book->timestamp->format(DATE_ATOM)],
                'Created' => $book->timestamp->format(DATE_ATOM),
                'CrossRevisionId' => $book->uuid,
                'Id' => $book->uuid,
                'IsRemoved' => false,
                'IsHiddenFromArchive' => false,
                'IsLocked' => false,
                'LastModified' => $lastModified,
                'OriginCategory' => 'Imported',
                'RevisionId' => $book->uuid,
                'Status' => 'Active',
            ],
            'BookMetadata' => $this->metadata($book),
        ];
    }
}
