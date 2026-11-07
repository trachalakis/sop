<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Dashboard\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back office's front door: the Dashboard (`/admin/`).
 *
 * It briefly redirected to Reports, when the older dashboard was retired. The new one is the Vue section
 * `frontend/src/admin/sections/dashboard/`, whose props are `Api\Dashboard\ListData::payload()` -- the same builder
 * `GET /admin/api/dashboard` answers, so first paint and every poll cannot disagree. Unlike Reports it keeps no
 * state in the URL (it is always "the current trading day"), so serving it from `/admin/` alone does not mint a
 * second bookmarkable address. Reports stays at `/admin/reports`.
 */
final class Homepage
{
    public function __construct(private Twig $twig, private ListData $dashboard)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'dashboard',
            'pageTitle' => 'Dashboard',
            'activeNavLink' => 'dashboard',
            'props' => $this->dashboard->payload(),
        ]);
    }
}
