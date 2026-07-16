<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

final class HttpException extends RuntimeException
{
    public function __construct(
        private readonly int $statusCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message = 'Requête invalide.'): self
    {
        return new self(400, $message);
    }

    public static function unauthorized(string $message = 'Authentification requise.'): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message = 'Accès refusé.'): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = 'Page introuvable.'): self
    {
        return new self(404, $message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
