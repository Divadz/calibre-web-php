<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\Request;

/**
 * Frontière impure de la résolution d'identité (§5.2) : seule classe qui touche $_SESSION.
 * Ordre de résolution cumulable : session PHP > cookie remember-me > HTTP Basic Auth.
 */
final class AuthContextResolver
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly RememberMeCookie $rememberMeCookie,
    ) {
    }

    public function resolve(Request $request): AuthContext
    {
        $fingerprint = AuthService::fingerprint($request->clientIp(), $request->userAgent());

        $fromSession = $this->resolveFromPhpSession($fingerprint);
        if ($fromSession !== null) {
            return $fromSession;
        }

        $fromRememberCookie = $this->resolveFromRememberCookie($request, $fingerprint);
        if ($fromRememberCookie !== null) {
            return $fromRememberCookie;
        }

        return $this->resolveFromBasicAuth($request) ?? AuthContext::anonymous();
    }

    private function resolveFromPhpSession(string $fingerprint): ?AuthContext
    {
        if (!isset($_SESSION['session_key'], $_SESSION['validator'])) {
            return null;
        }

        $user = $this->auth->resolveFromToken($_SESSION['session_key'], $_SESSION['validator'], $fingerprint);
        if ($user === null) {
            unset($_SESSION['session_key'], $_SESSION['validator']);

            return null;
        }

        return new AuthContext($user, $_SESSION['session_key']);
    }

    private function resolveFromRememberCookie(Request $request, string $fingerprint): ?AuthContext
    {
        $cookieValue = $request->cookie('remember_me');
        if ($cookieValue === null) {
            return null;
        }

        $parsed = $this->rememberMeCookie->parse($cookieValue);
        if ($parsed === null) {
            return null;
        }

        $user = $this->auth->resolveFromToken($parsed['sessionKey'], $parsed['validator'], $fingerprint);
        if ($user === null) {
            return null;
        }

        $_SESSION['session_key'] = $parsed['sessionKey'];
        $_SESSION['validator'] = $parsed['validator'];

        return new AuthContext($user, $parsed['sessionKey']);
    }

    private function resolveFromBasicAuth(Request $request): ?AuthContext
    {
        $credentials = $request->basicAuthCredentials();
        if ($credentials === null) {
            return null;
        }

        $user = $this->auth->resolveFromBasicAuth($credentials[0], $credentials[1]);

        return $user === null ? null : new AuthContext($user);
    }
}
