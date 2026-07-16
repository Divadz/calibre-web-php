<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Task\TaskRepository;
use App\Task\TaskStatus;
use App\Tests\Support\InMemoryDatabase;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskRepositoryTest extends TestCase
{
    private PDO $pdo;

    private TaskRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = InMemoryDatabase::migrated();
        $this->repo = new TaskRepository($this->pdo);
    }

    #[Test]
    public function enqueueStoresAWaitingTaskWithPayload(): void
    {
        $id = $this->repo->enqueue('thumbnails', ['sizes' => [200, 400]], 7);

        $tasks = $this->repo->recent();
        self::assertCount(1, $tasks);
        self::assertSame($id, $tasks[0]->id);
        self::assertSame('thumbnails', $tasks[0]->type);
        self::assertSame(TaskStatus::Waiting, $tasks[0]->status);
        self::assertSame([200, 400], $tasks[0]->payload['sizes']);
        self::assertSame(7, $tasks[0]->userId);
    }

    #[Test]
    public function claimNextReturnsOldestFirstAndMarksItRunning(): void
    {
        $first = $this->repo->enqueue('cleanup');
        $second = $this->repo->enqueue('thumbnails');

        $claimed = $this->repo->claimNext();
        self::assertNotNull($claimed);
        self::assertSame($first, $claimed->id);
        self::assertSame(TaskStatus::Running, $claimed->status);
        self::assertNotNull($claimed->startedAt);

        // Un second claim prend la tâche suivante, pas la même.
        self::assertSame($second, $this->repo->claimNext()?->id);
        // Plus rien en attente.
        self::assertNull($this->repo->claimNext());
    }

    #[Test]
    public function markSuccessAndMarkFailedFinaliseTheTask(): void
    {
        $ok = $this->repo->enqueue('cleanup');
        $ko = $this->repo->enqueue('cleanup');
        $this->repo->claimNext();
        $this->repo->claimNext();

        $this->repo->markSuccess($ok, 'fait');
        $this->repo->markFailed($ko, 'boom');

        $byId = [];
        foreach ($this->repo->recent() as $t) {
            $byId[$t->id] = $t;
        }
        self::assertSame(TaskStatus::Success, $byId[$ok]->status);
        self::assertSame('fait', $byId[$ok]->message);
        self::assertSame(100, $byId[$ok]->progress);
        self::assertNotNull($byId[$ok]->finishedAt);
        self::assertSame(TaskStatus::Failed, $byId[$ko]->status);
        self::assertSame('boom', $byId[$ko]->message);
    }

    #[Test]
    public function updateProgressIsClampedBetween0And100(): void
    {
        $id = $this->repo->enqueue('thumbnails');
        $this->repo->updateProgress($id, 150);
        self::assertSame(100, $this->repo->recent()[0]->progress);
        $this->repo->updateProgress($id, -5);
        self::assertSame(0, $this->repo->recent()[0]->progress);
    }

    #[Test]
    public function countWaitingReflectsQueueState(): void
    {
        $this->repo->enqueue('cleanup');
        $this->repo->enqueue('cleanup');
        self::assertSame(2, $this->repo->countWaiting());
        $this->repo->claimNext();
        self::assertSame(1, $this->repo->countWaiting());
    }

    #[Test]
    public function purgeCompletedBeforeRemovesOnlyOldTerminalTasks(): void
    {
        // Une tâche terminée ancienne (créée il y a 10 jours), une récente, une en attente.
        $old = $this->repo->enqueue('cleanup');
        $this->repo->claimNext();
        $this->repo->markSuccess($old);
        $this->pdo->prepare('UPDATE task_queue SET created_at = ? WHERE id = ?')
            ->execute([(new DateTimeImmutable('-10 days'))->format(DATE_ATOM), $old]);

        $recent = $this->repo->enqueue('cleanup');
        $this->repo->claimNext();
        $this->repo->markSuccess($recent);

        $waiting = $this->repo->enqueue('thumbnails');

        $deleted = $this->repo->purgeCompletedBefore(new DateTimeImmutable('-7 days'));

        self::assertSame(1, $deleted);
        $ids = array_map(static fn ($t) => $t->id, $this->repo->recent());
        self::assertNotContains($old, $ids);
        self::assertContains($recent, $ids);
        self::assertContains($waiting, $ids);
    }
}
