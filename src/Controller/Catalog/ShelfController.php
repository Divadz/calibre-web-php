<?php

declare(strict_types=1);

namespace App\Controller\Catalog;

use App\Auth\AuthContext;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Catalog\CustomColumnRepository;
use App\Catalog\Pagination;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/**
 * Navigation par colonne perso « étagère » (cahier des charges §7.1) : un index listant les valeurs
 * (avec le nombre de livres), et une page listant les livres d'une étagère donnée. S'appuie sur les
 * colonnes découvertes dynamiquement — la page reste vide et sans lien si la bibliothèque n'a pas de
 * colonne perso gérée.
 */
final class ShelfController
{
    private const int PER_PAGE = 24;

    public function __construct(
        private readonly CustomColumnRepository $columns,
        private readonly CalibreRepository $books,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    public function index(): Response
    {
        $this->authContext->requireLogin();

        $groups = [];
        foreach ($this->columns->supportedColumns() as $column) {
            $groups[] = ['column' => $column, 'values' => $this->columns->distinctValues($column)];
        }

        return Response::html($this->twig->render('catalog/shelves.twig', [
            'groups' => $groups,
        ]));
    }

    public function browse(): Response
    {
        $user = $this->authContext->requireLogin();

        $columnId = (int) ($this->request->query['col'] ?? 0);
        $value = trim((string) ($this->request->query['value'] ?? ''));
        $column = $this->columns->findSupportedById($columnId);
        if ($column === null || $value === '') {
            throw HttpException::notFound('Étagère introuvable.');
        }

        $filter = CatalogFilter::forUser($user);
        $page = max(1, (int) ($this->request->query['page'] ?? 1));
        $total = $this->books->countByCustomValue($column->id, $value, $filter);
        $pagination = new Pagination($page, self::PER_PAGE, $total);
        $books = $this->books->listByCustomValue($column->id, $value, self::PER_PAGE, $pagination->offset(), $filter, \App\Catalog\BookOrder::AuthorSeries);

        return Response::html($this->twig->render('catalog/shelf_books.twig', [
            'column' => $column,
            'value' => $value,
            'books' => $books,
            'pagination' => $pagination,
        ]));
    }
}
