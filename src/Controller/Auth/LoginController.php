<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Auth\AuthService;
use App\Auth\RememberMeCookie;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/**
 * Session classique (§5.2). Le contrôleur manipule directement $_SESSION/setcookie() — c'est
 * la frontière volontairement "impure" du système ; toute la logique de vérification vit dans
 * AuthService (testé unitairement), ce contrôleur n'est que de la glue HTTP.
 */
final class LoginController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly RememberMeCookie $rememberMeCookie,
        private readonly Request $request,
        private readonly Environment $twig,
        private readonly bool $secureCookies,
    ) {
    }

    public function show(): Response
    {
        return Response::html($this->twig->render('auth/login.twig', [
            'error' => null,
            'next' => $this->request->query['next'] ?? '/',
        ]));
    }

    public function submit(): Response
    {
        $username = (string) $this->request->post('username', '');
        $password = (string) $this->request->post('password', '');
        $rememberMe = $this->request->post('remember_me') !== null;
        $next = (string) $this->request->post('next', '/');

        $fingerprint = AuthService::fingerprint($this->request->clientIp(), $this->request->userAgent());
        $session = $this->auth->login($username, $password, $fingerprint);

        if ($session === null) {
            return Response::html($this->twig->render('auth/login.twig', [
                'error' => 'Identifiant ou mot de passe incorrect.',
                'next' => $next,
            ]), 401);
        }

        $_SESSION['session_key'] = $session->sessionKey;
        $_SESSION['validator'] = $session->validator;

        $response = Response::redirect($next === '' ? '/' : $next);

        if ($rememberMe) {
            $cookieValue = $this->rememberMeCookie->sign($session->sessionKey, $session->validator);
            setcookie('remember_me', $cookieValue, [
                'expires' => time() + 60 * 60 * 24 * 30,
                'path' => '/',
                'secure' => $this->secureCookies,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        return $response;
    }
}
