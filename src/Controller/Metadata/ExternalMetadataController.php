<?php

declare(strict_types=1);

namespace App\Controller\Metadata;

use App\Auth\Role;
use App\Auth\User;
use App\Catalog\Book;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Metadata\MetadataProvider;
use App\Upload\BookFormValues;
use Twig\Environment;

/**
 * Recherche de métadonnées externes (cahier des charges §7.1) : l'utilisateur cherche un livre chez
 * une source (Google Books), choisit un candidat, et le formulaire d'édition se pré-remplit avec ses
 * valeurs (fusionnées sur la fiche existante) — il relit puis enregistre via le flux d'édition normal.
 * Aucune écriture n'a lieu ici : la sauvegarde reste explicite côté utilisateur.
 */
final class ExternalMetadataController
{
    /** Champs de formulaire transportés entre la page de résultats et le pré-remplissage. */
    private const array FIELDS = [
        'title', 'authors', 'series', 'series_index', 'publisher',
        'tags', 'languages', 'rating', 'comment', 'identifiers', 'pubdate',
    ];

    public function __construct(
        private readonly CalibreRepository $books,
        private readonly MetadataProvider $provider,
        private readonly \App\Auth\AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    public function search(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Edit);
        $book = $this->requireBook($id, $user);

        $query = trim((string) ($this->request->query['q'] ?? ''));
        $candidates = [];
        if ($query !== '') {
            foreach ($this->provider->search($query, 6) as $meta) {
                $candidates[] = ['meta' => $meta, 'values' => BookFormValues::fromExternal($meta)];
            }
        }

        return Response::html($this->twig->render('edit/metadata_search.twig', [
            'book' => $book,
            'query' => $query,
            'defaultQuery' => $query !== '' ? $query : trim($book->title . ' ' . ($book->authorNames()[0] ?? '')),
            'candidates' => $candidates,
            'searched' => $query !== '',
            'source' => $this->provider->name(),
        ]));
    }

    public function apply(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Edit);
        $book = $this->requireBook($id, $user);

        $overlay = [];
        foreach (self::FIELDS as $field) {
            $overlay[$field] = (string) ($this->request->post[$field] ?? '');
        }

        return Response::html($this->twig->render('edit/metadata.twig', [
            'book' => $book,
            'values' => BookFormValues::merge(BookFormValues::fromBook($book), $overlay),
            'created' => false,
            'error' => null,
            'imported' => true,
        ]));
    }

    private function requireBook(string $id, User $user): Book
    {
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));
        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        return $book;
    }
}
