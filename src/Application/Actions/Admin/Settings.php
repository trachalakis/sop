<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back-office Settings page (B14) — LAYOUT ONLY for now (owner decision 2026-12-13: which settings are needed
 * is not decided yet). The Vue section holds sample values in the browser; nothing is read from or written to the
 * database, there is no API, and no app reads these settings.
 */
final class Settings
{
    public function __construct(private Twig $twig)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'settings',
            'pageTitle' => 'Ρυθμίσεις',
            'activeNavLink' => 'settings',
            'props' => new \stdClass(),
        ]);
    }
}
