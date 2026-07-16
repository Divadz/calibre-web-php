<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Auth\RemoteAuthTokenRepository;
use App\Auth\SessionRepository;
use App\Task\Task;
use App\Task\TaskHandler;
use App\Task\TaskRepository;
use DateTimeImmutable;

/**
 * Nettoyage périodique (cahier des charges §8.1, équivalent de TaskClean) : sessions et tokens
 * Magic Link expirés, et purge des tâches terminées trop anciennes. Idempotent, à planifier en cron.
 */
final class CleanupHandler implements TaskHandler
{
    public function __construct(
        private readonly SessionRepository $sessions,
        private readonly RemoteAuthTokenRepository $tokens,
        private readonly TaskRepository $tasks,
    ) {
    }

    public function type(): string
    {
        return 'cleanup';
    }

    public function handle(Task $task): string
    {
        $retentionDays = max(1, (int) ($task->payload['task_retention_days'] ?? 7));

        $sessions = $this->sessions->deleteExpired();
        $tokens = $this->tokens->deleteExpired();
        $purged = $this->tasks->purgeCompletedBefore(
            (new DateTimeImmutable())->modify("-{$retentionDays} days"),
        );

        return "Nettoyage : {$sessions} session(s) expirée(s), {$tokens} token(s) expiré(s), "
            . "{$purged} tâche(s) terminée(s) purgée(s).";
    }
}
