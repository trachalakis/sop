<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Settings;

use Application\Http\JsonResponse;
use Application\Services\Settings\SettingsStore;
use Application\Services\Settings\VatRates;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/settings` → `{sections: {<name>: {<field>: value}}}` — every stored section with every field
 * (defaults where nothing is stored). The one builder: the page props and every save answer it.
 *
 * `sections.vat` is the one section that is a LIST: the restaurant's VAT rates, `[{id, name, rate}]` in the owner's
 * order. They are rows of their own ({@see VatRates}), because menu items point at them.
 */
final class ListSettings
{
    /** The name of the list-shaped section that holds the VAT rates. */
    public const VAT = 'vat';

    public function __construct(private SettingsStore $store, private VatRates $vat)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** @return array{sections: array<string, array<string, mixed>>} */
    public function payload(): array
    {
        return ['sections' => $this->store->all() + [self::VAT => $this->vat->all()]];
    }
}
