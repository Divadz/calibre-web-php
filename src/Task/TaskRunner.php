<?php

declare(strict_types=1);

namespace App\Task;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Draine la file task_queue (cahier des charges §8.1) : réclame les tâches en attente une à une et
 * les confie au handler du type correspondant, en journalisant et en marquant success/failed. Borné
 * par $max tâches pour ne pas déborder la fenêtre du cron (invoqué chaque minute).
 */
final class TaskRunner
{
    /** @var array<string, TaskHandler> */
    private array $handlers = [];

    /**
     * @param list<TaskHandler> $handlers
     */
    public function __construct(
        private readonly TaskRepository $tasks,
        array $handlers,
        private readonly ?LoggerInterface $logger = null,
    ) {
        foreach ($handlers as $handler) {
            $this->handlers[$handler->type()] = $handler;
        }
    }

    /** Traite jusqu'à $max tâches en attente ; retourne le nombre effectivement traité. */
    public function run(int $max = 20): int
    {
        $processed = 0;

        while ($processed < $max) {
            $task = $this->tasks->claimNext();
            if ($task === null) {
                break;
            }

            $this->process($task);
            $processed++;
        }

        return $processed;
    }

    private function process(Task $task): void
    {
        $handler = $this->handlers[$task->type] ?? null;

        if ($handler === null) {
            $this->tasks->markFailed($task->id, "Type de tâche inconnu : {$task->type}");
            $this->logger?->warning('Tâche sans handler', ['id' => $task->id, 'type' => $task->type]);

            return;
        }

        try {
            $message = $handler->handle($task);
            $this->tasks->markSuccess($task->id, $message);
            $this->logger?->info('Tâche terminée', ['id' => $task->id, 'type' => $task->type, 'message' => $message]);
        } catch (Throwable $exception) {
            $this->tasks->markFailed($task->id, $exception->getMessage());
            $this->logger?->error('Tâche échouée', ['id' => $task->id, 'type' => $task->type, 'exception' => $exception]);
        }
    }
}
