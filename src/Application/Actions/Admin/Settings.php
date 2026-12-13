<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Settings\ListSettings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back-office Settings page (B14). Props = the settings API's own payload: the STORED sections
 * (`SettingsSchema`). Every other tab on the page is still layout only -- sample values held in the browser -- until
 * its section is added to the schema (owner decision 2026-12-13: which settings are needed is not decided yet).
 */
final class Settings
{
    public function __construct(private Twig $twig, private ListSettings $list)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'settings',
            'pageTitle' => 'Ρυθμίσεις',
            'activeNavLink' => 'settings',
            'props' => $this->list->payload(),
        ]);
    }
}
