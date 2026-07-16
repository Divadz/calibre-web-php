<?php

declare(strict_types=1);

namespace App\Tests\Task\Handler;

use App\Auth\RemoteAuthTokenRepository;
use App\Auth\SessionRepository;
use App\Task\Handler\CleanupHandler;
use App\Task\Task;
use App\Task\TaskRepository;
use App\Task\TaskStatus;
use App\Tests\Support\InMemoryDatabase;
use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CleanupHandlerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = InMemoryDatabase::migrated();
        $this->pdo->exec('PRAGMA foreign_keys = OFF'); // on insère des sessions sans créer d'utilisateur
    }

    #[Test]
    public function deletesExpiredSessionsTokensAndOldTasks(): void
    {
        $past = (new DateTimeImmutable('-1 hour'))->format(DATE_ATOM);
        $future = (new DateTimeImmutable('+1 hour'))->format(DATE_ATOM);
        $now = (new DateTimeImmutable())->format(DATE_ATOM);

        $this->insertSession('expiree', $past);
        $this->insertSession('valide', $future);
        $this->insertToken('tok-expire', $past);
        $this->insertToken('tok-valide', $future);

        $tasks = new TaskRepository($this->pdo);
        $oldTask = $tasks->enqueue('cleanup');
        $tasks->claimNext();
        $tasks->markSuccess($oldTask);
        $this->pdo->prepare('UPDATE task_queue SET created_at = ? WHERE id = ?')
            ->execute([(new DateTimeImmutable('-30 days'))->format(DATE_ATOM), $oldTask]);

        $handler = new CleanupHandler(
            new SessionRepository($this->pdo),
            new RemoteAuthTokenRepository($this->pdo),
            $tasks,
        );

        $message = $handler->handle($this->task(['task_retention_days' => 7]));

        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM user_sessions WHERE session_key = 'valide'")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM user_sessions WHERE session_key = 'expiree'")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM remote_auth_tokens WHERE token = 'tok-valide'")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM remote_auth_tokens WHERE token = 'tok-expire'")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM task_queue')->fetchColumn());
        self::assertStringContainsString('1 session', $message);
    }

    private function insertSession(string $key, string $expiresAt): void
    {
        $this->pdo->prepare(
            'INSERT INTO user_sessions (user_id, session_key, random_hash, expires_at, created_at) VALUES (1, ?, ?, ?, ?)',
        )->execute([$key, 'hash', $expiresAt, (new DateTimeImmutable())->format(DATE_ATOM)]);
    }

    private function insertToken(string $token, string $expiresAt): void
    {
        $this->pdo->prepare(
            'INSERT INTO remote_auth_tokens (token, user_id, verified, expires_at, created_at) VALUES (?, NULL, 0, ?, ?)',
        )->execute([$token, $expiresAt, (new DateTimeImmutable())->format(DATE_ATOM)]);
    }

    /** @param array<string, mixed> $payload */
    private function task(array $payload): Task
    {
        return new Task(1, 'cleanup', $payload, TaskStatus::Running, 0, null, null, new DateTimeImmutable(), null, null);
    }
}
