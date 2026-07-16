<?php

declare(strict_types=1);

namespace App\Task;

use DateTimeImmutable;

/** Une tâche de fond de la file task_queue (cahier des charges §8.1). */
final class Task
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly array $payload,
        public readonly TaskStatus $status,
        public readonly int $progress,
        public readonly ?string $message,
        public readonly ?int $userId,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $startedAt,
        public readonly ?DateTimeImmutable $finishedAt,
    ) {
    }
}
