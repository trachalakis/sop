<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Printers\ListPrinters;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Printers page: the Vue shell, with the API's own payload embedded as props so the cards have their status,
 * routes and queue counts on first paint (spec 2026-10-30-printers-page-design 1.8).
 *
 * It takes the legacy path. The new page **is** `/admin/printers`, so the legacy list action is replaced here
 * rather than left to redirect: a redirect would mean two addresses for one screen, and the old one is what every
 * legacy page's breadcrumb already points at.
 *
 * `?tab=`, `?printer=` and `?menu=` are read by the Vue section, not here. They say which card is open and which
 * tab is showing and select nothing from the server, so there is no query to sanitise and no question the endpoint
 * could refuse -- unlike Reports, where the URL chooses the figures.
 */
final class Printers
{
    public function __construct(
        private Twig $twig,
        private ListPrinters $printers
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'printers',
            'pageTitle' => 'Εκτυπωτές',
            'activeNavLink' => 'printers',
            'props' => $this->printers->payload(),
        ]);
    }
}
