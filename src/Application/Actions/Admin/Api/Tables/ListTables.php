<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListTables
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, ['tables' => TableSerializer::collection($this->tables->findAllOrdered())]);
    }
}
