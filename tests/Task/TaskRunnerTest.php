<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Task\Task;
use App\Task\TaskHandler;
use App\Task\TaskRepository;
use App\Task\TaskRunner;
use App\Task\TaskStatus;
use App\Tests\Support\InMemoryDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TaskRunnerTest extends TestCase
{
    private TaskRepository $repo;

    protected function setUp(): void
    {
        $this->repo = new TaskRepository(InMemoryDatabase::migrated());
    }

    #[Test]
    public function dispatchesToTheHandlerMatchingTheTypeAndMarksSuccess(): void
    {
        $handler = $this->handler('demo', static fn (Task $t): string => 'ok:' . $t->id);
        $runner = new TaskRunner($this->repo, [$handler]);
        $id = $this->repo->enqueue('demo');

        self::assertSame(1, $runner->run());

        $task = $this->repo->recent()[0];
        self::assertSame(TaskStatus::Success, $task->status);
        self::assertSame('ok:' . $id, $task->message);
    }

    #[Test]
    public function marksFailedWhenTheHandlerThrows(): void
    {
        $handler = $this->handler('demo', static fn (): string => throw new RuntimeException('cassé'));
        $runner = new TaskRunner($this->repo, [$handler]);
        $this->repo->enqueue('demo');

        $runner->run();

        $task = $this->repo->recent()[0];
        self::assertSame(TaskStatus::Failed, $task->status);
        self::assertSame('cassé', $task->message);
    }

    #[Test]
    public function marksFailedForAnUnknownTaskType(): void
    {
        $runner = new TaskRunner($this->repo, []);
        $this->repo->enqueue('inconnu');

        $runner->run();

        $task = $this->repo->recent()[0];
        self::assertSame(TaskStatus::Failed, $task->status);
        self::assertStringContainsString('inconnu', (string) $task->message);
    }

    #[Test]
    public function processesMultipleTasksUpToTheMax(): void
    {
        $count = 0;
        $handler = $this->handler('demo', function () use (&$count): string {
            $count++;

            return 'ok';
        });
        $runner = new TaskRunner($this->repo, [$handler]);
        for ($i = 0; $i < 5; $i++) {
            $this->repo->enqueue('demo');
        }

        $processed = $runner->run(max: 3);

        self::assertSame(3, $processed);
        self::assertSame(3, $count);
        self::assertSame(2, $this->repo->countWaiting());
    }

    /**
     * @param callable(Task): string $fn
     */
    private function handler(string $type, callable $fn): TaskHandler
    {
        return new class ($type, $fn) implements TaskHandler {
            /** @param callable(Task): string $fn */
            public function __construct(private string $t, private $fn)
            {
            }

            public function type(): string
            {
                return $this->t;
            }

            public function handle(Task $task): string
            {
                return ($this->fn)($task);
            }
        };
    }
}
