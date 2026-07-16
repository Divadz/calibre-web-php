<?php

declare(strict_types=1);

namespace App\Http;

/** Implémenté par Response (corps en mémoire) et FileResponse (streaming disque). */
interface Sendable
{
    public function send(): void;
}
