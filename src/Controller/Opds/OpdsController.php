<?php

declare(strict_types=1);

namespace App\Controller\Opds;

use App\Auth\AuthContext;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\MimeTypes;
use App\Catalog\Pagination;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/**
 * OPDS 1.2 en lecture seule (cahier des charges §5.5) : navigation + acquisition + recherche.
 * Périmètre volontairement resserré pour le Lot 3 (racine, nouveautés, recherche) plutôt que
 * les ~25 facettes du projet Python d'origine (par auteur/série/tag/lettre...) — couvre le
 * besoin réel (parcourir + télécharger depuis une liseuse), le reste est une extension future
 * si le besoin se confirme à l'usage.
 */
final class OpdsController
{
    private const int PER_PAGE = 20;

    public function __construct(
        private readonly CalibreRepository $books,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    public function root(): Response
    {
        $this->authContext->requireLogin();

        return Response::xml($this->twig->render('opds/root.xml.twig', [
            'updated' => $this->now(),
        ]));
    }

    public function openSearchDescription(): Response
    {
        return new Response(
            $this->twig->render('opds/opensearch.xml.twig'),
            200,
            ['Content-Type' => 'application/opensearchdescription+xml; charset=utf-8'],
        );
    }

    public function new(): Response
    {
        $user = $this->authContext->requireLogin();
        $filter = CatalogFilter::forUser($user);

        $page = $this->requestedPage();
        $total = $this->books->countVisible($filter);
        $pagination = new Pagination($page, self::PER_PAGE, $total);
        $books = $this->books->listRecent(self::PER_PAGE, $pagination->offset(), $filter);

        return Response::xml($this->twig->render('opds/acquisition.xml.twig', [
            'feedId' => 'urn:calibre-web-php:new',
            'title' => 'Livres récents',
            'selfHref' => '/opds/new',
            'books' => $books,
            'formatsByBook' => $this->formatsByBook($books),
            'pagination' => $pagination,
            'pageHrefPattern' => '/opds/new?page=%d',
            'updated' => $this->now(),
        ]));
    }

    public function search(): Response
    {
        $user = $this->authContext->requireLogin();
        $filter = CatalogFilter::forUser($user);

        $query = trim((string) ($this->request->query['q'] ?? ''));
        $page = $this->requestedPage();

        if ($query === '') {
            return Response::xml($this->twig->render('opds/acquisition.xml.twig', [
                'feedId' => 'urn:calibre-web-php:search',
                'title' => 'Recherche',
                'selfHref' => '/opds/search',
                'books' => [],
                'formatsByBook' => [],
                'pagination' => null,
                'pageHrefPattern' => '/opds/search?q=' . rawurlencode($query) . '&page=%d',
                'updated' => $this->now(),
            ]));
        }

        $total = $this->books->countSearch($query, $filter);
        $pagination = new Pagination($page, self::PER_PAGE, $total);
        $books = $this->books->search($query, self::PER_PAGE, $pagination->offset(), $filter);

        return Response::xml($this->twig->render('opds/acquisition.xml.twig', [
            'feedId' => 'urn:calibre-web-php:search:' . md5($query),
            'title' => 'Recherche : ' . $query,
            'selfHref' => '/opds/search?q=' . rawurlencode($query),
            'books' => $books,
            'formatsByBook' => $this->formatsByBook($books),
            'pagination' => $pagination,
            'pageHrefPattern' => '/opds/search?q=' . rawurlencode($query) . '&page=%d',
            'updated' => $this->now(),
        ]));
    }

    /**
     * @param list<\App\Catalog\BookSummary> $books
     * @return array<int, list<\App\Catalog\BookFormat>>
     */
    private function formatsByBook(array $books): array
    {
        $formats = [];
        foreach ($books as $book) {
            $formats[$book->id] = $this->books->formatsForBook($book->id);
        }

        return $formats;
    }

    private function requestedPage(): int
    {
        return max(1, (int) ($this->request->query['page'] ?? 1));
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format(DATE_ATOM);
    }
}
