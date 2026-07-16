<?php

declare(strict_types=1);

namespace App\Controller\Conversion;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Catalog\CalibreRepository;
use App\Catalog\CatalogFilter;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Task\TaskRepository;

/**
 * Met en file une conversion de format demandée depuis la fiche livre (cahier des charges §8.x) :
 * KEPUB (Kobo) ou AZW3 (Kindle), avec option d'envoi Kindle une fois le fichier produit. Le travail
 * réel est fait de façon asynchrone par {@see \App\Task\Handler\ConvertHandler} ; le contrôleur se
 * contente de valider la demande, enregistrer la tâche et rediriger avec un statut.
 */
final class ConversionController
{
    private const array TARGET_PROVIDERS = [
        'KEPUB' => 'kepubify',
        'AZW3' => 'cloudconvert',
        'MOBI' => 'cloudconvert',
    ];

    public function __construct(
        private readonly CalibreRepository $books,
        private readonly TaskRepository $tasks,
        private readonly AuthContext $authContext,
        private readonly Request $request,
    ) {
    }

    public function convert(string $id): Response
    {
        $user = $this->authContext->requireRole(Role::Download);
        $book = $this->books->findById((int) $id, CatalogFilter::forUser($user));
        if ($book === null) {
            throw HttpException::notFound('Livre introuvable.');
        }

        $toFormat = strtoupper((string) $this->request->post('to_format', ''));
        if (!isset(self::TARGET_PROVIDERS[$toFormat])) {
            throw HttpException::badRequest('Format de conversion non pris en charge.');
        }

        if ($book->hasFormat($toFormat)) {
            return Response::redirect("/book/{$id}?convert=exists");
        }

        $payload = [
            'book_id' => $book->id,
            'to_format' => $toFormat,
            'provider' => self::TARGET_PROVIDERS[$toFormat],
        ];
        if ($this->request->post('deliver_to_kindle') !== null) {
            $payload['deliver_to_kindle'] = true;
        }

        $this->tasks->enqueue('convert', $payload, $user->id);

        return Response::redirect("/book/{$id}?convert=queued");
    }
}
