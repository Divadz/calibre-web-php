<?php

declare(strict_types=1);

namespace App\Controller\Kobo;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\CoverService;
use App\Catalog\MimeTypes;
use App\Http\FileResponse;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Sendable;
use App\Kobo\KoboBookFormatter;
use App\Kobo\SyncToken;
use App\Security\CommentSanitizer;

/**
 * Synchronisation Kobo (cahier des charges §7.3). Authentification par token dans le chemin
 * d'URL (/kobo/{token}/...), indépendante du système session/Basic Auth du reste de
 * l'application — un appareil Kobo ne peut suivre ni l'un ni l'autre.
 *
 * ATTENTION : implémenté à partir de la documentation communautaire du protocole (non
 * officiel), sans accès à un appareil réel pour validation au moment du portage (cf. §9 du
 * cahier des charges). La logique de delta sync (SyncToken, pagination) est testée
 * unitairement ; la structure JSON exacte attendue par le firmware Kobo reste à confirmer
 * en conditions réelles.
 */
final class KoboController
{
    private const int SYNC_BATCH_SIZE = 100;

    public function __construct(
        private readonly UserRepository $users,
        private readonly CalibreRepository $books,
        private readonly CoverService $covers,
        private readonly Request $request,
        private readonly string $libraryDirectory,
        private readonly string $baseUrl,
        private readonly ?CommentSanitizer $sanitizer = null,
    ) {
    }

    private function authenticate(string $token): User
    {
        $user = $this->users->findByKoboSyncToken($token);
        if ($user === null) {
            throw HttpException::unauthorized('Token Kobo invalide.');
        }

        return $user;
    }

    public function initialization(string $token): Response
    {
        $this->authenticate($token);
        $base = "{$this->baseUrl}/kobo/{$token}";

        return Response::json([
            'Resources' => [
                'image_host' => $base,
                'library_sync' => "{$base}/v1/library/sync",
                'library_items' => "{$base}/v1/library/{ItemIds}",
                'library_metadata' => "{$base}/v1/library/{Ids}/metadata",
                'library_tags' => "{$base}/v1/library/tags",
                'reading_state' => "{$base}/v1/library/{Id}/state",
            ],
        ]);
    }

    public function sync(string $token): Response
    {
        $user = $this->authenticate($token);
        $filter = CatalogFilter::forUser($user);
        $syncToken = SyncToken::decode($this->request->header('x-kobo-synctoken'));

        $books = $this->books->listChangedSince($syncToken->booksLastModified, self::SYNC_BATCH_SIZE, $filter);

        $formatter = new KoboBookFormatter($this->baseUrl, $token, $this->sanitizer);
        $isFirstSync = $syncToken->booksLastModified === null;
        $entries = array_map(
            static fn ($book) => [$isFirstSync ? 'NewEntitlement' : 'ChangedEntitlement' => $formatter->entitlement($book)],
            $books,
        );

        $newToken = $books === []
            ? $syncToken
            : $syncToken->withBooksLastModified($books[array_key_last($books)]->lastModified);

        $response = Response::json($entries)->withHeader('x-kobo-synctoken', $newToken->encode());

        if (count($books) === self::SYNC_BATCH_SIZE) {
            $response = $response->withHeader('x-kobo-sync', 'continue');
        }

        return $response;
    }

    public function metadata(string $token, string $uuid): Response
    {
        $user = $this->authenticate($token);
        $book = $this->books->findByUuid($uuid, CatalogFilter::forUser($user));

        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        return Response::json([(new KoboBookFormatter($this->baseUrl, $token, $this->sanitizer))->metadata($book)]);
    }

    public function download(string $token, string $uuid, string $format): Sendable
    {
        $user = $this->authenticate($token);
        $book = $this->books->findByUuid($uuid, CatalogFilter::forUser($user));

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

        return new FileResponse(
            $path,
            MimeTypes::forExtension($bookFormat->format),
            $bookFormat->filename(),
            forceDownload: true,
            rangeHeader: $this->request->header('Range'),
        );
    }

    public function cover(string $token, string $uuid): Sendable
    {
        $user = $this->authenticate($token);
        $book = $this->books->findByUuid($uuid, CatalogFilter::forUser($user));

        if ($book === null) {
            return new FileResponse($this->covers->placeholderPath(), 'image/jpeg', 'cover.jpg', forceDownload: false);
        }

        $path = $this->covers->thumbnailPath($book->id, $book->path, $book->hasCover, 600);

        return new FileResponse($path, 'image/jpeg', 'cover.jpg', forceDownload: false);
    }

    /** Pas de persistance de l'état de lecture pour l'instant (§7.3, hors périmètre initial) — accusé de réception minimal. */
    public function state(string $token, string $uuid): Response
    {
        $this->authenticate($token);

        return Response::json(['RequestResult' => 'Success']);
    }

    /** Pas d'étagères/collections dans l'application (Lot 2 les a dépriorisées) — liste vide honnête. */
    public function tags(string $token): Response
    {
        $this->authenticate($token);

        return Response::json([]);
    }

    /** Filet de sécurité pour toute route Kobo non explicitement gérée — évite un 404 brutal côté firmware. */
    public function catchAll(string $token, string $rest = ''): Response
    {
        $this->authenticate($token);

        return Response::json([]);
    }
}
