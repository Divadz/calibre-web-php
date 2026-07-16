<?php

declare(strict_types=1);

namespace App\Task;

/**
 * Exécuteur d'un type de tâche de fond (cahier des charges §8.1). Chaque handler déclare le type
 * qu'il traite et effectue le travail ; il retourne un message de succès ou lève une exception en
 * cas d'échec (le {@see TaskRunner} se charge de marquer la tâche success/failed en conséquence).
 */
interface TaskHandler
{
    public function type(): string;

    public function handle(Task $task): string;
}
