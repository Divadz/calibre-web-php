<?php

declare(strict_types=1);

namespace App\Controller\Catalog;

use App\Auth\AuthContext;
use App\Catalog\BookOrder;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\Pagination;
use App\Catalog\SeriesGroup;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/** Accueil (liste des livres récents) et recherche simple (cahier des charges §5.1). */
final class CatalogController
{
    private const int PER_PAGE = 24;

    /** Tag Calibre qui désigne les mangas (comparaison sans tenir compte de la casse). */
    private const string MANGA_TAG = 'Manga';

    public function __construct(
        private readonly CalibreRepository $books,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    public function index(): Response
    {
        $this->authContext->requireLogin();
        $filter = CatalogFilter::forUser($this->authContext->user());

        $page = $this->requestedPage();
        $total = $this->books->countVisible($filter);
        $pagination = new Pagination($page, self::PER_PAGE, $total);
        // Par défaut : par auteur puis série ; « ?tri=recents » pour les derniers ajouts.
        $order = BookOrder::fromQuery($this->request->query['tri'] ?? null);
        $books = $this->books->listBooks(self::PER_PAGE, $pagination->offset(), $filter, $order);

        return Response::html($this->twig->render('catalog/index.twig', [
            'books' => $books,
            'pagination' => $pagination,
            'order' => $order->value,
        ]));
    }

    public function search(): Response
    {
        $this->authContext->requireLogin();
        $filter = CatalogFilter::forUser($this->authContext->user());

        $query = trim((string) ($this->request->query['q'] ?? ''));
        $page = $this->requestedPage();

        if ($query === '') {
            return Response::html($this->twig->render('catalog/search.twig', [
                'query' => '',
                'books' => [],
                'pagination' => null,
            ]));
        }

        $total = $this->books->countSearch($query, $filter);
        $pagination = new Pagination($page, self::PER_PAGE, $total);
        $books = $this->books->search($query, self::PER_PAGE, $pagination->offset(), $filter, BookOrder::AuthorSeries);

        return Response::html($this->twig->render('catalog/search.twig', [
            'query' => $query,
            'books' => $books,
            'pagination' => $pagination,
        ]));
    }

    /** Vue Manga : livres portant le tag « Manga », regroupés par série (tomes dans l'ordre). */
    public function manga(): Response
    {
        $this->authContext->requireLogin();
        $filter = CatalogFilter::forUser($this->authContext->user());

        $books = $this->books->listByTagForSeries(self::MANGA_TAG, $filter);

        return Response::html($this->twig->render('catalog/manga.twig', [
            'groups' => SeriesGroup::group($books),
            'bookCount' => count($books),
        ]));
    }

    private function requestedPage(): int
    {
        return max(1, (int) ($this->request->query['page'] ?? 1));
    }
}
