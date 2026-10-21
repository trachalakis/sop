<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortTables
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['ids']) || !is_array($body['ids'])) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ids');
        }

        foreach ($body['ids'] as $value) {
            if (!(is_int($value) || (is_string($value) && ctype_digit($value)))) {
                return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
            }
        }

        $wanted = array_values(array_unique(array_map('intval', $body['ids'])));
        $byId = [];
        foreach ($this->tables->findAllOrdered() as $table) {
            $byId[(int) $table->getId()] = $table;
        }

        $ordered = [];
        foreach ($wanted as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        // Tables not in the request keep their relative order after the listed ones.
        foreach ($byId as $table) {
            $ordered[] = $table;
        }

        $position = 1;
        foreach ($ordered as $table) {
            $table->setPosition($position++);
        }
        $this->tables->persist($ordered[0] ?? null);

        TableInput::clearCache();

        return JsonResponse::ok($response, null, 204);
    }
}
