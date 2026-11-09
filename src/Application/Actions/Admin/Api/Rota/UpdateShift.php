<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Rota;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `PUT /admin/api/rota/shifts/{id}` `{date, userId, roleId, startAt, endAt}`: edit a planned shift. Rules: {@see RotaWriter}. */
final class UpdateShift
{
    public function __construct(private RotaWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        try {
            $answer = $this->writer->update($args['id'] ?? null, $body);
        } catch (HoursRefusal $refusal) {
            return JsonResponse::error($response, $refusal->status, $refusal->errorCode, $refusal->getMessage(), $refusal->fields);
        }

        return JsonResponse::ok($response, $answer);
    }
}
