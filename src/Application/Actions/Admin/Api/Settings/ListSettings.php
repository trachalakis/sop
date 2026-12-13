<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Settings;

use Application\Http\JsonResponse;
use Application\Services\Settings\SettingsStore;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/settings` → `{sections: {<name>: {<field>: value}}}` — every stored section with every field
 * (defaults where nothing is stored). The one builder: the page props and every save answer it.
 */
final class ListSettings
{
    public function __construct(private SettingsStore $store)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** @return array{sections: array<string, array<string, mixed>>} */
    public function payload(): array
    {
        return ['sections' => $this->store->all()];
    }
}
