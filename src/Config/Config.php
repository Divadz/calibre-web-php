<?php

declare(strict_types=1);

namespace App\Config;

use Dotenv\Dotenv;
use RuntimeException;

final class Config
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(
        private readonly string $projectRoot,
        private readonly array $values,
    ) {
    }

    public static function fromEnvFile(string $projectRoot): self
    {
        $dotenv = Dotenv::createImmutable($projectRoot);
        $dotenv->safeLoad();

        return new self($projectRoot, $_ENV);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->values[$key] ?? $default;

        return $value === null ? null : (string) $value;
    }

    public function getRequired(string $key): string
    {
        $value = $this->get($key);

        if ($value === null || $value === '') {
            throw new RuntimeException("Variable d'environnement requise manquante : {$key}");
        }

        return $value;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);

        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function isDebug(): bool
    {
        return $this->getBool('APP_DEBUG', false);
    }

    public function isProduction(): bool
    {
        return $this->get('APP_ENV', 'local') === 'production';
    }

    /** Résout un chemin relatif à la racine du projet ; laisse les chemins absolus inchangés. */
    public function resolvePath(string $path): string
    {
        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        return $this->projectRoot . DIRECTORY_SEPARATOR . $path;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path);
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }
}
