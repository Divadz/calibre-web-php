<?php

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use PDO;

final class UserRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    public function findById(int $id): ?User
    {
        $statement = $this->connection->prepare('SELECT * FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);

        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function findByUsername(string $username): ?User
    {
        $statement = $this->connection->prepare('SELECT * FROM users WHERE username = :username');
        $statement->execute(['username' => $username]);

        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /** @return list<User> */
    public function all(): array
    {
        $statement = $this->connection->query('SELECT * FROM users ORDER BY username');

        return array_map($this->hydrate(...), $statement === false ? [] : $statement->fetchAll());
    }

    public function usernameExists(string $username): bool
    {
        return $this->findByUsername($username) !== null;
    }

    public function findByKoboSyncToken(string $token): ?User
    {
        $statement = $this->connection->prepare('SELECT * FROM users WHERE kobo_sync_token = :token');
        $statement->execute(['token' => $token]);

        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * @param list<string> $allowedTags
     * @param list<string> $deniedTags
     */
    public function create(
        string $username,
        ?string $email,
        string $passwordHash,
        RoleSet $roles,
        array $allowedTags,
        array $deniedTags,
        string $locale,
    ): User {
        $now = (new DateTimeImmutable())->format(DATE_ATOM);

        $statement = $this->connection->prepare(
            <<<'SQL'
            INSERT INTO users (username, email, password_hash, role, allowed_tags, denied_tags, locale, created_at, updated_at)
            VALUES (:username, :email, :password_hash, :role, :allowed_tags, :denied_tags, :locale, :created_at, :updated_at)
            SQL,
        );
        $statement->execute([
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $roles->toInt(),
            'allowed_tags' => json_encode($allowedTags, JSON_THROW_ON_ERROR),
            'denied_tags' => json_encode($deniedTags, JSON_THROW_ON_ERROR),
            'locale' => $locale,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findById((int) $this->connection->lastInsertId());
    }

    /**
     * @param list<string> $allowedTags
     * @param list<string> $deniedTags
     */
    public function update(
        int $id,
        ?string $email,
        RoleSet $roles,
        array $allowedTags,
        array $deniedTags,
        string $locale,
    ): void {
        $statement = $this->connection->prepare(
            <<<'SQL'
            UPDATE users
            SET email = :email, role = :role, allowed_tags = :allowed_tags,
                denied_tags = :denied_tags, locale = :locale, updated_at = :updated_at
            WHERE id = :id
            SQL,
        );
        $statement->execute([
            'email' => $email,
            'role' => $roles->toInt(),
            'allowed_tags' => json_encode($allowedTags, JSON_THROW_ON_ERROR),
            'denied_tags' => json_encode($deniedTags, JSON_THROW_ON_ERROR),
            'locale' => $locale,
            'updated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'id' => $id,
        ]);
    }

    public function updateKindleEmail(int $id, ?string $kindleEmail): void
    {
        $statement = $this->connection->prepare(
            'UPDATE users SET kindle_email = :kindle_email, updated_at = :updated_at WHERE id = :id',
        );
        $statement->execute([
            'kindle_email' => $kindleEmail,
            'updated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'id' => $id,
        ]);
    }

    public function updateKoboSyncToken(int $id, ?string $token): void
    {
        $statement = $this->connection->prepare(
            'UPDATE users SET kobo_sync_token = :token, updated_at = :updated_at WHERE id = :id',
        );
        $statement->execute([
            'token' => $token,
            'updated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'id' => $id,
        ]);
    }

    public function updatePassword(int $id, string $passwordHash): void
    {
        $statement = $this->connection->prepare(
            'UPDATE users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id',
        );
        $statement->execute([
            'password_hash' => $passwordHash,
            'updated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'id' => $id,
        ]);
    }

    public function delete(int $id): void
    {
        $statement = $this->connection->prepare('DELETE FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);
    }

    public function countAdmins(): int
    {
        // Deux paramètres distincts liés à la même valeur : PDO/SQLite n'autorise pas la
        // réutilisation d'un même paramètre nommé plusieurs fois dans une requête préparée.
        // bindValue(..., PDO::PARAM_INT) explicite requis : execute([...]) lierait '1' en
        // PDO::PARAM_STR par défaut, et SQLite calcule mal un AND bit à bit sur du texte.
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM users WHERE (role & :mask1) = :mask2',
        );
        $statement->bindValue('mask1', Role::Admin->value, PDO::PARAM_INT);
        $statement->bindValue('mask2', Role::Admin->value, PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): User
    {
        return new User(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: $row['email'] === null ? null : (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            roles: RoleSet::fromInt((int) $row['role']),
            allowedTags: json_decode((string) $row['allowed_tags'], true, flags: JSON_THROW_ON_ERROR),
            deniedTags: json_decode((string) $row['denied_tags'], true, flags: JSON_THROW_ON_ERROR),
            locale: (string) $row['locale'],
            kindleEmail: $row['kindle_email'] === null ? null : (string) $row['kindle_email'],
            koboSyncToken: $row['kobo_sync_token'] === null ? null : (string) $row['kobo_sync_token'],
        );
    }
}
