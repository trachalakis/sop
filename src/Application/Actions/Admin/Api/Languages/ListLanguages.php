<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListLanguages
{
    public function __construct(private LanguageApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /**
     * Everything the languages page needs; also the page action's `data` prop.
     *
     * The payload itself is built by the support, because every write answers it too and four actions reaching
     * for this one is four actions depending on the read endpoint.
     */
    public function payload(): array
    {
        return $this->support->payload();
    }
}
