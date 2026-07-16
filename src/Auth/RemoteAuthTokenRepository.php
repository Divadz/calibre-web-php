<?php

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use PDO;

final class RemoteAuthTokenRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    public function create(string $token, DateTimeImmutable $expiresAt): RemoteAuthToken
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
            INSERT INTO remote_auth_tokens (token, user_id, verified, expires_at, created_at)
            VALUES (:token, NULL, 0, :expires_at, :created_at)
            SQL,
        );
        $statement->execute([
            'token' => $token,
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'created_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ]);

        return $this->findByToken($token);
    }

    public function findByToken(string $token): ?RemoteAuthToken
    {
        $statement = $this->connection->prepare('SELECT * FROM remote_auth_tokens WHERE token = :token');
        $statement->execute(['token' => $token]);

        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function markVerified(string $token, int $userId): void
    {
        $statement = $this->connection->prepare(
            'UPDATE remote_auth_tokens SET user_id = :user_id, verified = 1 WHERE token = :token',
        );
        $statement->bindValue('user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue('token', $token, PDO::PARAM_STR);
        $statement->execute();
    }

    public function delete(string $token): void
    {
        $statement = $this->connection->prepare('DELETE FROM remote_auth_tokens WHERE token = :token');
        $statement->execute(['token' => $token]);
    }

    /** @return int Nombre de tokens expirés supprimés. */
    public function deleteExpired(): int
    {
        $statement = $this->connection->prepare('DELETE FROM remote_auth_tokens WHERE expires_at < :now');
        $statement->execute(['now' => (new DateTimeImmutable())->format(DATE_ATOM)]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): RemoteAuthToken
    {
        return new RemoteAuthToken(
            id: (int) $row['id'],
            token: (string) $row['token'],
            userId: $row['user_id'] === null ? null : (int) $row['user_id'],
            verified: (bool) $row['verified'],
            expiresAt: new DateTimeImmutable((string) $row['expires_at']),
        );
    }
}
