<?php

declare(strict_types=1);

namespace App\Auth;

use DateInterval;
use DateTimeImmutable;

/**
 * Magic Link (cahier des charges §5.2) : une liseuse ouvre /remote/login, affiche un token ;
 * un appareil déjà connecté confirme (verify) ; la liseuse récupère la session en pollant
 * (consume). Token à usage unique, expiration courte (10 min, comme le projet Python d'origine).
 */
final class RemoteLoginService
{
    private const string TOKEN_LIFETIME = 'PT10M';

    public function __construct(
        private readonly RemoteAuthTokenRepository $tokens,
        private readonly UserRepository $users,
        private readonly AuthService $auth,
    ) {
    }

    public function generate(): string
    {
        $token = bin2hex(random_bytes(24));

        $this->tokens->create($token, (new DateTimeImmutable())->add(new DateInterval(self::TOKEN_LIFETIME)));

        return $token;
    }

    /** Appelé depuis l'appareil déjà connecté pour valider le token affiché par le nouvel appareil. */
    public function verify(string $token, int $userId): bool
    {
        $record = $this->tokens->findByToken($token);
        if ($record === null || $record->isExpired() || $record->verified) {
            return false;
        }

        $this->tokens->markVerified($token, $userId);

        return true;
    }

    /** Appelé en polling par l'appareil demandeur ; retourne une session dès que le token est validé. */
    public function consume(string $token, ?string $ipFingerprint = null): ?AuthSession
    {
        $record = $this->tokens->findByToken($token);
        if ($record === null || $record->isExpired() || !$record->verified || $record->userId === null) {
            return null;
        }

        $user = $this->users->findById($record->userId);
        if ($user === null) {
            return null;
        }

        $this->tokens->delete($token);

        return $this->auth->loginAs($user, $ipFingerprint);
    }
}
