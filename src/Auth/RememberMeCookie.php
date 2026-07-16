<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Cahier des charges §5.2 : cookie "remember me" signé (HMAC-SHA256, clé applicative dédiée).
 * Pattern sélecteur/validateur : le cookie transporte le validateur en clair, seule sa
 * version hachée est stockée en base (user_sessions.random_hash) — une fuite de la base ne
 * permet donc pas de forger un cookie valide.
 */
final class RememberMeCookie
{
    private const string SEPARATOR = '.';

    public function __construct(
        private readonly string $secret,
    ) {
    }

    public function sign(string $sessionKey, string $validator): string
    {
        $payload = $sessionKey . self::SEPARATOR . $validator;
        $signature = $this->hmac($payload);

        return $payload . self::SEPARATOR . $signature;
    }

    /** @return array{sessionKey: string, validator: string}|null */
    public function parse(string $cookieValue): ?array
    {
        $parts = explode(self::SEPARATOR, $cookieValue, 3);
        if (count($parts) !== 3) {
            return null;
        }

        [$sessionKey, $validator, $signature] = $parts;
        $expectedSignature = $this->hmac($sessionKey . self::SEPARATOR . $validator);

        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        return ['sessionKey' => $sessionKey, 'validator' => $validator];
    }

    private function hmac(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret . '|remember-me');
    }
}
