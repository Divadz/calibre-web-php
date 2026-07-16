<?php

declare(strict_types=1);

namespace App\Admin;

use PDO;
use Throwable;

/**
 * Rassemble l'état système pour la page d'administration (cahier des charges §5.8) : version/limites
 * PHP, occupation disque et quota du compte (surveillance après l'incident quota), tailles et
 * volumétrie des bases, tâches de fond, extrait des logs. Frontière impure (FS, exec, DB) : non
 * testée unitairement ; les briques pures sont {@see ByteSize} et {@see QuotaParser}.
 */
final class SystemDiagnostics
{
    public function __construct(
        private readonly PDO $calibre,
        private readonly PDO $app,
        private readonly string $libraryDbPath,
        private readonly string $appDbPath,
        private readonly string $logDirectory,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        return [
            'php' => $this->php(),
            'disk' => $this->disk(),
            'quota' => $this->quota(),
            'database' => $this->database(),
            'tasks' => $this->tasks(),
            'log' => $this->latestLog(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function php(): array
    {
        $extensions = ['pdo_sqlite', 'gd', 'curl', 'zip', 'fileinfo', 'mbstring', 'intl', 'dom', 'openssl', 'opcache'];
        $loaded = [];
        foreach ($extensions as $ext) {
            $loaded[$ext] = extension_loaded($ext);
        }

        return [
            'version' => PHP_VERSION,
            'memory_limit' => ini_get('memory_limit'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'opcache' => function_exists('opcache_get_status'),
            'extensions' => $loaded,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function disk(): array
    {
        $free = @disk_free_space($this->libraryDbPath === '' ? '.' : dirname($this->libraryDbPath));
        $total = @disk_total_space($this->libraryDbPath === '' ? '.' : dirname($this->libraryDbPath));

        return [
            'free' => $free === false ? null : (int) $free,
            'total' => $total === false ? null : (int) $total,
        ];
    }

    private function quota(): ?QuotaUsage
    {
        if (!function_exists('exec') || in_array('exec', array_map(trim(...), explode(',', (string) ini_get('disable_functions'))), true)) {
            return null;
        }

        try {
            $output = [];
            @exec('quota -s 2>/dev/null', $output);

            return QuotaParser::parse(implode("\n", $output));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        return [
            'metadata_size' => $this->fileSize($this->libraryDbPath),
            'app_size' => $this->fileSize($this->appDbPath),
            'books' => $this->count($this->calibre, 'books'),
            'users' => $this->count($this->app, 'users'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tasks(): array
    {
        $counts = ['waiting' => 0, 'running' => 0, 'success' => 0, 'failed' => 0];
        try {
            $rows = $this->app->query("SELECT status, COUNT(*) AS n FROM task_queue GROUP BY status")?->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $counts[(string) $row['status']] = (int) $row['n'];
            }
            $lastFinished = $this->app->query("SELECT MAX(finished_at) FROM task_queue")?->fetchColumn();
        } catch (Throwable) {
            $lastFinished = null;
        }

        return ['counts' => $counts, 'last_finished' => $lastFinished !== false ? $lastFinished : null];
    }

    /**
     * @return array<string, mixed>
     */
    private function latestLog(int $lines = 30): array
    {
        $files = glob(rtrim($this->logDirectory, '/\\') . '/*.log') ?: [];
        if ($files === []) {
            return ['file' => null, 'tail' => ''];
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $latest = $files[0];
        $content = @file($latest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return [
            'file' => basename($latest),
            'tail' => implode("\n", array_slice($content, -$lines)),
        ];
    }

    private function fileSize(string $path): ?int
    {
        if (!is_file($path)) {
            return null;
        }
        $size = @filesize($path);

        return $size === false ? null : $size;
    }

    private function count(PDO $pdo, string $table): ?int
    {
        try {
            return (int) $pdo->query("SELECT COUNT(*) FROM {$table}")?->fetchColumn();
        } catch (Throwable) {
            return null;
        }
    }
}
