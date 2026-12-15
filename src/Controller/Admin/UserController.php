<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Auth\AuthContext;
use App\Auth\PasswordHasher;
use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Catalog\SuggestionRepository;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/** CRUD utilisateurs (§5.2 : création exclusivement par l'admin, pas d'inscription publique). */
final class UserController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
        /** Tags de la bibliothèque : les tags autorisés / interdits doivent en faire partie. */
        private readonly SuggestionRepository $tagCatalog,
    ) {
    }

    public function index(): Response
    {
        $this->authContext->requireRole(Role::Admin);

        return Response::html($this->twig->render('admin/users/index.twig', [
            'users' => $this->users->all(),
            'roles' => Role::cases(),
        ]));
    }

    public function newForm(): Response
    {
        $this->authContext->requireRole(Role::Admin);

        return Response::html($this->twig->render('admin/users/form.twig', [
            'user' => null,
            'roles' => Role::cases(),
            'error' => null,
        ]));
    }

    public function create(): Response
    {
        $this->authContext->requireRole(Role::Admin);

        $username = trim((string) $this->request->post('username', ''));
        $password = (string) $this->request->post('password', '');

        if ($username === '' || $password === '') {
            return $this->formError('Nom d\'utilisateur et mot de passe requis.');
        }

        if ($this->users->usernameExists($username)) {
            return $this->formError("Le nom d'utilisateur '{$username}' existe déjà.");
        }

        $allowed = $this->knownTags('allowed_tags');
        $denied = $this->knownTags('denied_tags');
        if (($message = $this->unknownTagsMessage($allowed, $denied)) !== null) {
            return $this->formError($message);
        }

        $created = $this->users->create(
            username: $username,
            email: $this->emailOrNull(),
            passwordHash: $this->hasher->hash($password),
            roles: $this->rolesFromRequest(),
            allowedTags: $allowed['tags'],
            deniedTags: $denied['tags'],
            locale: (string) $this->request->post('locale', 'fr'),
        );
        $this->users->updateKindleEmail($created->id, $this->emailOrNull('kindle_email'));

        return Response::redirect('/admin/users');
    }

    public function editForm(string $id): Response
    {
        $this->authContext->requireRole(Role::Admin);

        $user = $this->users->findById((int) $id);
        if ($user === null) {
            throw HttpException::notFound('Utilisateur introuvable.');
        }

        return Response::html($this->twig->render('admin/users/form.twig', [
            'user' => $user,
            'roles' => Role::cases(),
            'error' => null,
        ]));
    }

    public function update(string $id): Response
    {
        $this->authContext->requireRole(Role::Admin);

        $user = $this->users->findById((int) $id);
        if ($user === null) {
            throw HttpException::notFound('Utilisateur introuvable.');
        }

        $newRoles = $this->rolesFromRequest();
        if ($user->isAdmin() && !$newRoles->has(Role::Admin) && $this->users->countAdmins() <= 1) {
            return $this->formError('Impossible de retirer le rôle admin au dernier administrateur.', $user);
        }

        $allowed = $this->knownTags('allowed_tags', $user->allowedTags);
        $denied = $this->knownTags('denied_tags', $user->deniedTags);
        if (($message = $this->unknownTagsMessage($allowed, $denied)) !== null) {
            return $this->formError($message, $user);
        }

        $this->users->update(
            id: $user->id,
            email: $this->emailOrNull(),
            roles: $newRoles,
            allowedTags: $allowed['tags'],
            deniedTags: $denied['tags'],
            locale: (string) $this->request->post('locale', 'fr'),
        );

        $this->users->updateKindleEmail($user->id, $this->emailOrNull('kindle_email'));

        $newPassword = (string) $this->request->post('password', '');
        if ($newPassword !== '') {
            $this->users->updatePassword($user->id, $this->hasher->hash($newPassword));
        }

        return Response::redirect('/admin/users');
    }

    public function generateKoboToken(string $id): Response
    {
        $this->authContext->requireRole(Role::Admin);

        $user = $this->users->findById((int) $id);
        if ($user === null) {
            throw HttpException::notFound('Utilisateur introuvable.');
        }

        $this->users->updateKoboSyncToken($user->id, bin2hex(random_bytes(16)));

        return Response::redirect("/admin/users/{$id}/edit");
    }

    public function delete(string $id): Response
    {
        $admin = $this->authContext->requireRole(Role::Admin);

        $userId = (int) $id;
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw HttpException::notFound('Utilisateur introuvable.');
        }

        if ($user->id === $admin->id) {
            throw HttpException::forbidden('Impossible de supprimer son propre compte.');
        }

        if ($user->isAdmin() && $this->users->countAdmins() <= 1) {
            throw HttpException::forbidden('Impossible de supprimer le dernier administrateur.');
        }

        $this->users->delete($userId);

        return Response::redirect('/admin/users');
    }

    private function formError(string $message, ?User $user = null): Response
    {
        return Response::html($this->twig->render('admin/users/form.twig', [
            'user' => $user,
            'roles' => Role::cases(),
            'error' => $message,
        ]), 422);
    }

    private function rolesFromRequest(): RoleSet
    {
        $selected = $this->request->post['roles'] ?? [];
        $roles = RoleSet::none();

        foreach ((array) $selected as $roleValue) {
            $role = Role::tryFrom((int) $roleValue);
            if ($role !== null) {
                $roles = $roles->with($role);
            }
        }

        return $roles;
    }

    /** @return list<string> */
    private function tagsFromRequest(string $field): array
    {
        $raw = (string) $this->request->post($field, '');
        $tags = array_map('trim', explode(',', $raw));

        return array_values(array_filter($tags, static fn (string $tag): bool => $tag !== ''));
    }

    /**
     * Tags autorisés / interdits du formulaire, ramenés à leur écriture exacte dans Calibre. Ces champs
     * ne créent pas de tag : un tag absent de la bibliothèque est refusé (faute de frappe = filtre sans
     * effet), sauf s'il figurait déjà sur le compte (tag renommé ou supprimé depuis dans Calibre).
     *
     * @param list<string> $alreadyOnAccount
     * @return array{tags: list<string>, unknown: list<string>}
     */
    private function knownTags(string $field, array $alreadyOnAccount = []): array
    {
        $requested = $this->tagsFromRequest($field);
        $existing = $this->tagCatalog->existingTags($requested);
        $kept = array_map('mb_strtolower', $alreadyOnAccount);

        $tags = [];
        $unknown = [];
        foreach ($requested as $tag) {
            $key = mb_strtolower($tag);
            if (isset($existing[$key])) {
                $tags[] = $existing[$key];
            } elseif (in_array($key, $kept, true)) {
                $tags[] = $tag;
            } else {
                $unknown[] = $tag;
            }
        }

        return ['tags' => array_values(array_unique($tags)), 'unknown' => $unknown];
    }

    /**
     * @param array{tags: list<string>, unknown: list<string>} ...$checks
     */
    private function unknownTagsMessage(array ...$checks): ?string
    {
        $unknown = array_merge(...array_map(static fn (array $c): array => $c['unknown'], $checks));

        return $unknown === []
            ? null
            : 'Tag(s) inconnu(s) dans la bibliothèque : ' . implode(', ', $unknown) . '. Choisissez des tags existants.';
    }

    private function emailOrNull(string $field = 'email'): ?string
    {
        $email = trim((string) $this->request->post($field, ''));

        return $email === '' ? null : $email;
    }
}
