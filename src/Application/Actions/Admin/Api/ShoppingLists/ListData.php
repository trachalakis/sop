<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\ShoppingLists;

use Application\Http\JsonResponse;
use Application\Serializers\ShoppingListAdminSerializer;
use Domain\Repositories\ShoppingListsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/shopping-lists?offset=` — the back-office Shopping Lists index. {@see self::payload()} is the one
 * builder the page action and every "show more" fetch answer, so first paint and the first fetch cannot disagree.
 * Server-paginated by offset so a year of daily lists never ships at once; a garbled offset opens the first page.
 */
final class ListData
{
    public const LIMIT = 50;

    public function __construct(private ShoppingListsRepository $lists)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payloadFromQuery($request->getQueryParams()));
    }

    /** The one parser for the query, shared by the API and the page action. */
    public function payloadFromQuery(array $q): array
    {
        $offset = isset($q['offset']) && is_string($q['offset']) ? $q['offset'] : null;

        return $this->payload($offset !== null && ctype_digit($offset) && strlen($offset) < 9 ? (int) $offset : 0);
    }

    public function payload(?int $offset = 0): array
    {
        $offset = max(0, $offset ?? 0);
        $page = $this->lists->summaryPage(self::LIMIT, $offset);

        return [
            'rows' => array_map([ShoppingListAdminSerializer::class, 'indexRow'], $page['rows']),
            'total' => $page['total'],
            'limit' => self::LIMIT,
            'offset' => $offset,
        ];
    }
}
