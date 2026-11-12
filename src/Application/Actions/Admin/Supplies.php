<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Supplies\ListSupplies;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/** The Supplies page: groups, supplies, suppliers and units, embedded as Vue props. */
final class Supplies
{
    public function __construct(
        private Twig $twig,
        private ListSupplies $list
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        // Highlight the sidebar link for the tab being shown (Προμήθειες / Προμηθευτές); the sidebar then re-syncs
        // client-side as the page switches tabs without a reload.
        $onSuppliers = ($request->getQueryParams()['tab'] ?? null) === 'suppliers';

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'supplies',
            'pageTitle' => 'Προμήθειες',
            'activeNavLink' => $onSuppliers ? 'suppliers' : 'supplies',
            'props' => [
                'data' => $this->list->payload(),
            ],
        ]);
    }
}
