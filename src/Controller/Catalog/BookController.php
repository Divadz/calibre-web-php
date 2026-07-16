<?php

declare(strict_types=1);

namespace App\Controller\Catalog;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Auth\User;
use App\Catalog\Book;
use App\Catalog\BookFormat;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\CoverService;
use App\Catalog\CustomColumnRepository;
use App\Catalog\FormatExtensions;
use App\Catalog\MimeTypes;
use App\Http\FileResponse;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Sendable;
use App\Mail\MailerService;
use Throwable;
use Twig\Environment;

/** Fiche livre, couverture, téléchargement et envoi Kindle (cahier des charges §5.1, §5.7, §6.6). */
final class BookController
{
    public function __construct(
        private readonly CalibreRepository $books,
        private readonly CoverService $covers,
        private readonly MailerService $mailer,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
        private readonly string $libraryDirectory,
        private readonly bool $cloudConvertEnabled = false,
        private readonly bool $kepubifyEnabled = false,
        private readonly ?CustomColumnRepository $customColumns = null,
    ) {
    }

    public function show(string $id): Response
    {
        $user = $this->authContext->requireLogin();
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));

        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        $canSendToKindle = $this->mailer->isConfigured() && ($user->kindleEmail ?? '') !== '';

        return Response::html($this->twig->render('catalog/book.twig', [
            'book' => $book,
            'canSendToKindle' => $canSendToKindle,
            'kindleStatus' => $this->request->query['kindle'] ?? null,
            // Conversions (§8.x) : une option n'est proposée que si son moteur est configuré et que
            // le format n'existe pas déjà. L'AZW3 peut être livré directement sur le Kindle.
            'canConvertAzw3' => $this->cloudConvertEnabled && !$book->hasFormat('AZW3'),
            'canConvertKepub' => $this->kepubifyEnabled && $book->hasFormat('EPUB') && !$book->hasFormat('KEPUB'),
            'convertStatus' => $this->request->query['convert'] ?? null,
            // Colonnes perso « étagère » (§7.1) : chaque valeur pointe vers la navigation par étagère.
            'shelves' => $this->shelvesFor($book->id),
        ]));
    }

    /**
     * Valeurs des colonnes perso « étagère » d'un livre, groupées par colonne (vide si aucune
     * colonne perso dans la bibliothèque).
     *
     * @return list<array{columnId: int, name: string, values: list<string>}>
     */
    private function shelvesFor(int $bookId): array
    {
        if ($this->customColumns === null) {
            return [];
        }

        $groups = [];
        foreach ($this->customColumns->supportedColumns() as $column) {
            $values = $this->customColumns->valuesForBook($column, $bookId);
            if ($values !== []) {
                $groups[] = ['columnId' => $column->id, 'name' => $column->name, 'values' => $values];
            }
        }

        return $groups;
    }

    public function cover(string $id): Sendable
    {
        $user = $this->authContext->requireLogin();
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));

        if ($book === null) {
            return new FileResponse($this->covers->placeholderPath(), 'image/jpeg', 'cover.jpg', forceDownload: false);
        }

        $size = max(50, min(600, (int) ($this->request->query['size'] ?? 300)));
        $path = $this->covers->thumbnailPath($book->id, $book->path, $book->hasCover, $size);

        return new FileResponse($path, 'image/jpeg', 'cover.jpg', forceDownload: false);
    }

    public function download(string $id, string $format): Sendable
    {
        $user = $this->authContext->requireRole(Role::Download);
        [$book, $bookFormat, $path] = $this->resolveBookFormatAndPath($id, $format, $user);

        return new FileResponse(
            $path,
            MimeTypes::forExtension($bookFormat->format),
            $this->downloadFilename($book, $bookFormat),
            forceDownload: true,
            rangeHeader: $this->request->header('Range'),
        );
    }

    public function sendToKindle(string $id, string $format): Response
    {
        $user = $this->authContext->requireLogin();

        if (($user->kindleEmail ?? '') === '' || !$this->mailer->isConfigured()) {
            throw HttpException::forbidden("Envoi Kindle non disponible (adresse non configurée ou serveur mail absent).");
        }

        [$book, $bookFormat, $path] = $this->resolveBookFormatAndPath($id, $format, $user);

        try {
            $this->mailer->sendAttachment(
                $user->kindleEmail,
                $book->title,
                'Envoyé depuis Calibre-Web PHP.',
                $path,
                $this->downloadFilename($book, $bookFormat),
            );
            $status = 'sent';
        } catch (Throwable) {
            $status = 'error';
        }

        return Response::redirect("/book/{$id}?kindle={$status}");
    }

    /**
     * @return array{0: Book, 1: BookFormat, 2: string}
     */
    private function resolveBookFormatAndPath(string $id, string $format, User $user): array
    {
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));
        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        $bookFormat = $book->format($format);
        if ($bookFormat === null) {
            throw HttpException::notFound('Format indisponible pour ce livre.');
        }

        $path = rtrim($this->libraryDirectory, '/\\') . '/' . $book->path . '/' . $bookFormat->filename();
        if (!is_file($path)) {
            throw HttpException::notFound('Fichier introuvable sur le serveur.');
        }

        return [$book, $bookFormat, $path];
    }

    private function downloadFilename(Book $book, BookFormat $bookFormat): string
    {
        $safeTitle = preg_replace('/[\/\\\\:*?"<>|]/u', '_', $book->title) ?? $book->title;

        return trim($safeTitle) . FormatExtensions::forFormat($bookFormat->format);
    }
}
