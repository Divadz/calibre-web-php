<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Auth\AuthContext;
use App\Auth\AuthService;
use App\Auth\RemoteLoginService;
use App\Http\Request;
use App\Http\Response;
use Twig\Environment;

/**
 * Magic Link (§5.2) : pensé pour les liseuses avec navigateur mais clavier e-ink pénible —
 * la liseuse affiche un lien/QR à valider depuis un appareil déjà connecté, sans mot de passe.
 */
final class RemoteLoginController
{
    public function __construct(
        private readonly RemoteLoginService $remoteLogin,
        private readonly AuthContext $authContext,
        private readonly Request $request,
        private readonly Environment $twig,
    ) {
    }

    /** GET /remote/login — à ouvrir depuis l'appareil qui veut se connecter. */
    public function show(): Response
    {
        $token = $this->remoteLogin->generate();

        return Response::html($this->twig->render('auth/remote_login.twig', [
            'token' => $token,
            'verifyUrl' => $this->absoluteUrl("/verify/{$token}"),
        ]));
    }

    /** GET /verify/{token} — ouvert depuis un appareil déjà connecté pour autoriser le nouveau. */
    public function verify(string $token): Response
    {
        $user = $this->authContext->requireLogin();

        $ok = $this->remoteLogin->verify($token, $user->id);

        return Response::html($this->twig->render('auth/remote_verify.twig', ['success' => $ok]));
    }

    /** POST /ajax/verify-token — pollé par l'appareil demandeur jusqu'à confirmation. */
    public function pollStatus(): Response
    {
        $token = (string) $this->request->post('token', '');
        $fingerprint = AuthService::fingerprint($this->request->clientIp(), $this->request->userAgent());

        $session = $this->remoteLogin->consume($token, $fingerprint);
        if ($session === null) {
            return Response::json(['status' => 'pending']);
        }

        $_SESSION['session_key'] = $session->sessionKey;
        $_SESSION['validator'] = $session->validator;

        return Response::json(['status' => 'verified']);
    }

    private function absoluteUrl(string $path): string
    {
        $scheme = ($_SERVER['HTTPS'] ?? '') !== '' ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

        return "{$scheme}://{$host}{$path}";
    }
}
