<?php

declare(strict_types=1);

namespace App\Task;

use DateTimeImmutable;
use JsonException;
use PDO;

/**
 * File de tâches de fond persistée dans app.db (cahier des charges §8.1) : mise en file, réclamation
 * atomique par le worker CLI, mise à jour du statut/progression, purge des tâches terminées.
 */
final class TaskRepository
{
    public function __construct(
        private readonly PDO $connection,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $type, array $payload = [], ?int $userId = null): int
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
            INSERT INTO task_queue (type, payload, status, progress, user_id, created_at)
            VALUES (:type, :payload, 'waiting', 0, :user_id, :created_at)
            SQL,
        );
        $statement->execute([
            'type' => $type,
            'payload' => $this->encode($payload),
            'user_id' => $userId,
            'created_at' => $this->now(),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Réclame la plus ancienne tâche en attente et la passe en 'running' de façon atomique
     * (le UPDATE conditionnel `AND status = 'waiting'` garantit qu'un seul worker l'obtient si
     * deux exécutions du cron se chevauchent). Retourne null si la file est vide.
     */
    public function claimNext(): ?Task
    {
        $row = $this->connection->query(
            "SELECT * FROM task_queue WHERE status = 'waiting' ORDER BY id LIMIT 1",
        )?->fetch();

        if ($row === false || $row === null) {
            return null;
        }

        $now = $this->now();
        $claim = $this->connection->prepare(
            "UPDATE task_queue SET status = 'running', started_at = :now WHERE id = :id AND status = 'waiting'",
        );
        $claim->execute(['now' => $now, 'id' => $row['id']]);

        if ($claim->rowCount() !== 1) {
            return null; // réclamée entre-temps par une exécution concurrente
        }

        $row['status'] = 'running';
        $row['started_at'] = $now;

        return $this->hydrate($row);
    }

    public function updateProgress(int $id, int $progress): void
    {
        $statement = $this->connection->prepare('UPDATE task_queue SET progress = :progress WHERE id = :id');
        $statement->execute(['progress' => max(0, min(100, $progress)), 'id' => $id]);
    }

    public function markSuccess(int $id, ?string $message = null): void
    {
        $this->finish($id, TaskStatus::Success, $message, 100);
    }

    public function markFailed(int $id, string $message): void
    {
        $this->finish($id, TaskStatus::Failed, $message, null);
    }

    /** Purge les tâches terminées créées avant $before ; retourne le nombre de lignes supprimées. */
    public function purgeCompletedBefore(DateTimeImmutable $before): int
    {
        $statement = $this->connection->prepare(
            "DELETE FROM task_queue WHERE status IN ('success', 'failed', 'cancelled') AND created_at < :before",
        );
        $statement->execute(['before' => $before->format(DATE_ATOM)]);

        return $statement->rowCount();
    }

    /** @return list<Task> Les plus récentes d'abord, pour l'affichage admin. */
    public function recent(int $limit = 50): array
    {
        $statement = $this->connection->prepare('SELECT * FROM task_queue ORDER BY id DESC LIMIT :limit');
        $statement->bindValue('limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map($this->hydrate(...), $statement->fetchAll());
    }

    public function countWaiting(): int
    {
        return (int) ($this->connection->query("SELECT COUNT(*) FROM task_queue WHERE status = 'waiting'")?->fetchColumn() ?: 0);
    }

    private function finish(int $id, TaskStatus $status, ?string $message, ?int $progress): void
    {
        $sql = 'UPDATE task_queue SET status = :status, message = :message, finished_at = :now';
        $params = ['status' => $status->value, 'message' => $message, 'now' => $this->now(), 'id' => $id];
        if ($progress !== null) {
            $sql .= ', progress = :progress';
            $params['progress'] = $progress;
        }
        $sql .= ' WHERE id = :id';

        $this->connection->prepare($sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Task
    {
        return new Task(
            id: (int) $row['id'],
            type: (string) $row['type'],
            payload: $this->decode((string) $row['payload']),
            status: TaskStatus::from((string) $row['status']),
            progress: (int) $row['progress'],
            message: $row['message'] === null ? null : (string) $row['message'],
            userId: $row['user_id'] === null ? null : (int) $row['user_id'],
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            startedAt: $row['started_at'] === null ? null : new DateTimeImmutable((string) $row['started_at']),
            finishedAt: $row['finished_at'] === null ? null : new DateTimeImmutable((string) $row['finished_at']),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return '{}';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $payload): array
    {
        try {
            $decoded = json_decode($payload === '' ? '{}' : $payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format(DATE_ATOM);
    }
}
