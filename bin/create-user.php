<?php

declare(strict_types=1);

/**
 * Création de compte en CLI (§5.2 du cahier des charges — pas d'inscription publique).
 * Sert notamment à créer le tout premier compte admin après déploiement.
 *
 * Usage :
 *   php bin/create-user.php --username=david --password=xxxx --roles=admin,download,upload,edit,delete,passwd,edit_shelves,viewer [--email=x@x] [--locale=fr]
 */

use App\Auth\PasswordHasher;
use App\Auth\Role;
use App\Auth\RoleSet;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Database\Connection;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = getopt('', ['username:', 'password:', 'email::', 'roles::', 'locale::']);

if (!isset($options['username'], $options['password'])) {
    fwrite(STDERR, "Usage : php bin/create-user.php --username=... --password=... [--email=...] [--roles=admin,download,...] [--locale=fr]\n");
    exit(1);
}

$config = Config::fromEnvFile(dirname(__DIR__));
$connection = new Connection($config);
$users = new UserRepository($connection->app());

$username = (string) $options['username'];
if ($users->usernameExists($username)) {
    fwrite(STDERR, "Un utilisateur '{$username}' existe déjà.\n");
    exit(1);
}

$roleNames = isset($options['roles']) ? explode(',', (string) $options['roles']) : ['download'];
$roles = RoleSet::none();
foreach ($roleNames as $roleName) {
    $role = matchRoleName(trim($roleName));
    if ($role === null) {
        fwrite(STDERR, "Rôle inconnu : {$roleName}\n");
        exit(1);
    }
    $roles = $roles->with($role);
}

$hasher = new PasswordHasher();
$user = $users->create(
    username: $username,
    email: isset($options['email']) ? (string) $options['email'] : null,
    passwordHash: $hasher->hash((string) $options['password']),
    roles: $roles,
    allowedTags: [],
    deniedTags: [],
    locale: isset($options['locale']) ? (string) $options['locale'] : 'fr',
);

fwrite(STDOUT, "Utilisateur '{$user->username}' créé (id {$user->id}), rôles : " . implode(', ', array_map(
    static fn (Role $role): string => $role->label(),
    $roles->toArray(),
)) . "\n");

function matchRoleName(string $name): ?Role
{
    return match (strtolower($name)) {
        'admin' => Role::Admin,
        'download' => Role::Download,
        'upload' => Role::Upload,
        'edit' => Role::Edit,
        'delete' => Role::Delete,
        'passwd' => Role::Passwd,
        'edit_shelves', 'editshelves' => Role::EditShelves,
        'viewer' => Role::Viewer,
        'anonymous' => Role::Anonymous,
        default => null,
    };
}
