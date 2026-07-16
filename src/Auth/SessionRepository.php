<?php

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use PDO;

final class SessionRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    public function create(
        int $userId,
        string $sessionKey,
        string $randomHash,
        ?string $ipFingerprint,
        DateTimeImmutable $expiresAt,
    ): UserSession {
        $statement = $this->connection->prepare(
            <<<'SQL'
            INSERT INTO user_sessions (user_id, session_key, random_hash, ip_fingerprint, expires_at, created_at)
            VALUES (:user_id, :session_key, :random_hash, :ip_fingerprint, :expires_at, :created_at)
            SQL,
        );
        $statement->execute([
            'user_id' => $userId,
            'session_key' => $sessionKey,
            'random_hash' => $randomHash,
            'ip_fingerprint' => $ipFingerprint,
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'created_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ]);

        return $this->findByKey($sessionKey);
    }

    public function findByKey(string $sessionKey): ?UserSession
    {
        $statement = $this->connection->prepare('SELECT * FROM user_sessions WHERE session_key = :session_key');
        $statement->execute(['session_key' => $sessionKey]);

        $row = $statement->fetch();

        return $row === false ? null : $this->hydrate($row);
    }

    public function deleteByKey(string $sessionKey): void
    {
        $statement = $this->connection->prepare('DELETE FROM user_sessions WHERE session_key = :session_key');
        $statement->execute(['session_key' => $sessionKey]);
    }

    public function deleteAllForUser(int $userId): void
    {
        $statement = $this->connection->prepare('DELETE FROM user_sessions WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
    }

    public function extendExpiry(string $sessionKey, DateTimeImmutable $newExpiry): void
    {
        $statement = $this->connection->prepare(
            'UPDATE user_sessions SET expires_at = :expires_at WHERE session_key = :session_key',
        );
        $statement->execute([
            'expires_at' => $newExpiry->format(DATE_ATOM),
            'session_key' => $sessionKey,
        ]);
    }

    /** @return int Nombre de sessions expirées supprimées. */
    public function deleteExpired(): int
    {
        $statement = $this->connection->prepare('DELETE FROM user_sessions WHERE expires_at < :now');
        $statement->execute(['now' => (new DateTimeImmutable())->format(DATE_ATOM)]);

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): UserSession
    {
        return new UserSession(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            sessionKey: (string) $row['session_key'],
            randomHash: (string) $row['random_hash'],
            ipFingerprint: $row['ip_fingerprint'] === null ? null : (string) $row['ip_fingerprint'],
            expiresAt: new DateTimeImmutable((string) $row['expires_at']),
        );
    }
}
