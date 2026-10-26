<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Http\JsonResponse;
use Application\Services\LanguageCatalog;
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

    /** Everything the languages page needs; also the page action's `data` prop. */
    public function payload(): array
    {
        $languages = $this->support->rows();
        $added = array_column($languages, 'locale');

        // A language is its row: the catalogue entry is hidden once a row holds its locale, and not before (de_AT
        // does not hide de_DE). The catalogue's own order is kept.
        $catalog = array_values(array_filter(
            LanguageCatalog::all(),
            fn(array $entry) => !in_array($entry['locale'], $added, true)
        ));

        $default = array_values(array_filter($languages, fn(array $row) => $row['isDefault']))[0] ?? null;

        return [
            'languages' => $languages,
            'catalog' => $catalog,
            'summary' => [
                'total' => count($languages),
                'active' => count(array_filter($languages, fn(array $row) => $row['isActive'])),
                'defaultCode' => $default['code'] ?? null,
            ],
        ];
    }
}
