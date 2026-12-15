<?php

declare(strict_types=1);

namespace App\Controller\Edit;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Catalog\SuggestionRepository;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;

/**
 * Point d'accès JSON d'auto-complétion pour le formulaire d'édition (§5.6) : renvoie les valeurs déjà
 * en base pour un champ (auteurs, série, éditeur, tags, langue). Réservé aux utilisateurs pouvant
 * éditer (mêmes droits que le formulaire lui-même) ; les tags sont aussi ouverts aux admins
 * (aide à la saisie des tags autorisés / interdits des comptes).
 */
final class SuggestController
{
    public function __construct(
        private readonly SuggestionRepository $suggestions,
        private readonly AuthContext $authContext,
        private readonly Request $request,
    ) {
    }

    public function suggest(): Response
    {
        $field = is_string($this->request->query['field'] ?? null) ? (string) $this->request->query['field'] : '';

        // Les admins en profitent aussi pour les tags autorisés / interdits des comptes (admin/users).
        $user = $this->authContext->requireLogin();
        if (!$user->hasRole(Role::Edit) && !($field === 'tags' && $user->isAdmin())) {
            throw HttpException::forbidden('Rôle requis : ' . Role::Edit->label() . '.');
        }

        $query = is_string($this->request->query['q'] ?? null) ? (string) $this->request->query['q'] : '';

        return Response::json($this->suggestions->suggest($field, $query, 10));
    }
}
