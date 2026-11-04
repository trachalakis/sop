<?php

declare(strict_types=1);

namespace Application\Actions\ReservationsApp\Api;

use Application\Http\JsonResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `PUT /reservations-app/api/reservations/{id}/tables`: [] clears, one assigns, two joins. The rules live in {@see ReservationWriter}. */
final class AssignTables
{
    public function __construct(private ReservationWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        try {
            $answer = $this->writer->assignTables((int) ($args['id'] ?? 0), $body);
        } catch (ReservationRefusal $refusal) {
            return ReservationWriter::refuse($response, $refusal);
        }

        return JsonResponse::ok($response, $answer);
    }
}
