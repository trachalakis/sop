<?php

declare(strict_types=1);

namespace Application\Actions\TakeOutApp;

use Application\Serializers\TakeOutRequestSerializer;
use Domain\Repositories\TakeOutRequestsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PendingRequests
{
    public function __construct(
        private TakeOutRequestsRepository $takeOutRequestsRepository
    ) {}

    public function __invoke(Request $request, Response $response)
    {
        $requests = [];
        foreach ($this->takeOutRequestsRepository->findPending() as $takeOutRequest) {
            // The legacy page reads the historical wall-clock string, not the new API's ISO 8601.
            $requests[] = array_replace(
                TakeOutRequestSerializer::row($takeOutRequest),
                ['createdAt' => $takeOutRequest->getCreatedAt()->format('Y-m-d H:i:s')]
            );
        }

        $response->getBody()->write(json_encode($requests));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
