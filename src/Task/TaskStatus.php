<?php

declare(strict_types=1);

namespace App\Task;

/** États d'une tâche de fond (cahier des charges §8.1), alignés sur la contrainte CHECK de task_queue. */
enum TaskStatus: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Success, self::Failed, self::Cancelled => true,
            self::Waiting, self::Running => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'En attente',
            self::Running => 'En cours',
            self::Success => 'Terminée',
            self::Failed => 'Échouée',
            self::Cancelled => 'Annulée',
        };
    }
}
