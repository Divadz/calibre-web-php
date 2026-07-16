<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Admin\SystemDiagnostics;
use App\Auth\AuthContext;
use App\Auth\Role;
use App\Http\Response;
use Twig\Environment;

/** Page d'administration « diagnostics » (cahier des charges §5.8), réservée aux administrateurs. */
final class DiagnosticsController
{
    public function __construct(
        private readonly SystemDiagnostics $diagnostics,
        private readonly AuthContext $authContext,
        private readonly Environment $twig,
    ) {
    }

    public function index(): Response
    {
        $this->authContext->requireRole(Role::Admin);

        return Response::html($this->twig->render('admin/diagnostics.twig', [
            'd' => $this->diagnostics->collect(),
        ]));
    }
}
