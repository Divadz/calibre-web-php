<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Auth\AuthContext;
use App\Auth\AuthService;
use App\Http\Response;

final class LogoutController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AuthContext $authContext,
    ) {
    }

    public function __invoke(): Response
    {
        $sessionKey = $this->authContext->sessionKey();
        if ($sessionKey !== null) {
            $this->auth->logout($sessionKey);
        }

        unset($_SESSION['session_key'], $_SESSION['validator']);
        setcookie('remember_me', '', ['expires' => time() - 3600, 'path' => '/']);

        return Response::redirect('/login');
    }
}
