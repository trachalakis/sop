<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Rota;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `DELETE /admin/api/rota/shifts/{id}`: remove a planned shift (hard delete). Rules: {@see RotaWriter}. */
final class DeleteShift
{
    public function __construct(private RotaWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        try {
            $answer = $this->writer->delete($args['id'] ?? null);
        } catch (HoursRefusal $refusal) {
            return JsonResponse::error($response, $refusal->status, $refusal->errorCode, $refusal->getMessage(), $refusal->fields);
        }

        return JsonResponse::ok($response, $answer);
    }
}
