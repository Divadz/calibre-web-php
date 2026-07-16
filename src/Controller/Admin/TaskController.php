<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Auth\AuthContext;
use App\Auth\Role;
use App\Http\Request;
use App\Http\Response;
use App\Task\TaskRepository;
use Twig\Environment;

/** Suivi et déclenchement manuel des tâches de fond (cahier des charges §8.1), réservé à l'admin. */
final class TaskController
{
    private const ENQUEUEABLE = ['cleanup', 'cover-backfill', 'thumbnails'];

    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    public function index(): Response
    {
        $this->authContext->requireRole(Role::Admin);

        return Response::html($this->twig->render('admin/tasks/index.twig', [
            'tasks' => $this->tasks->recent(50),
            'types' => self::ENQUEUEABLE,
            'waiting' => $this->tasks->countWaiting(),
        ]));
    }

    public function enqueue(): Response
    {
        $admin = $this->authContext->requireRole(Role::Admin);

        $type = (string) $this->request->post('type', '');
        if (in_array($type, self::ENQUEUEABLE, true)) {
            $this->tasks->enqueue($type, [], $admin->id);
        }

        return Response::redirect('/admin/tasks');
    }
}
