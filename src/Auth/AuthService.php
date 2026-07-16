<?php

declare(strict_types=1);

namespace App\Auth;

use DateInterval;
use DateTimeImmutable;

/**
 * Logique métier pure de l'authentification (cahier des charges §5.2) : ne touche jamais
 * $_SESSION/$_COOKIE directement (fait par l'appelant), pour rester unitairement testable.
 * Trois modes cumulables reproduits : session (via token stocké côté client), remember-me
 * (même mécanisme de token, cookie longue durée), HTTP Basic Auth (sans état, pour OPDS/Kobo).
 */
final class AuthService
{
    private const string SESSION_LIFETIME = 'P30D';

    private const string RENEWAL_THRESHOLD = 'P1D';

    public function __construct(
        private readonly UserRepository $users,
        private readonly SessionRepository $sessions,
        private readonly PasswordHasher $hasher,
        private readonly bool $enforceIpFingerprint = true,
    ) {
    }

    public function login(string $username, string $password, ?string $ipFingerprint = null): ?AuthSession
    {
        $user = $this->users->findByUsername($username);
        if ($user === null || !$this->hasher->verify($password, $user->passwordHash)) {
            return null;
        }

        return $this->createSession($user, $ipFingerprint);
    }

    /** Crée une session sans vérifier de mot de passe — utilisé par le Magic Link (§5.2). */
    public function loginAs(User $user, ?string $ipFingerprint = null): AuthSession
    {
        return $this->createSession($user, $ipFingerprint);
    }

    private function createSession(User $user, ?string $ipFingerprint): AuthSession
    {
        $sessionKey = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        $this->sessions->create(
            $user->id,
            $sessionKey,
            hash('sha256', $validator),
            $ipFingerprint,
            (new DateTimeImmutable())->add(new DateInterval(self::SESSION_LIFETIME)),
        );

        return new AuthSession($user, $sessionKey, $validator);
    }

    public function resolveFromToken(string $sessionKey, string $validator, ?string $ipFingerprint): ?User
    {
        $session = $this->sessions->findByKey($sessionKey);
        if ($session === null || $session->isExpired() || !$session->matchesValidator($validator)) {
            return null;
        }

        if ($this->enforceIpFingerprint && $session->ipFingerprint !== null && $ipFingerprint !== $session->ipFingerprint) {
            return null;
        }

        $this->renewIfNeeded($session);

        return $this->users->findById($session->userId);
    }

    private function renewIfNeeded(UserSession $session): void
    {
        $threshold = (new DateTimeImmutable())->add(new DateInterval(self::RENEWAL_THRESHOLD));
        if ($session->expiresAt > $threshold) {
            return;
        }

        $this->sessions->extendExpiry(
            $session->sessionKey,
            (new DateTimeImmutable())->add(new DateInterval(self::SESSION_LIFETIME)),
        );
    }

    public function resolveFromBasicAuth(string $username, string $password): ?User
    {
        $user = $this->users->findByUsername($username);
        if ($user === null || !$this->hasher->verify($password, $user->passwordHash)) {
            return null;
        }

        return $user;
    }

    public function logout(string $sessionKey): void
    {
        $this->sessions->deleteByKey($sessionKey);
    }

    public static function fingerprint(string $ip, string $userAgent): string
    {
        return hash('sha256', $ip . '|' . $userAgent);
    }
}
