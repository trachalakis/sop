<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use DateTimeImmutable;
use Domain\Services\PrintJobCreator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreatePrintJob
{
    public function __construct(private PrintJobCreator $creator)
    {
    }

    public function __invoke(Request $request, Response $response)
	{
		if ($request->getMethod() == 'POST') {
            $requestData = json_decode((string) $request->getBody(), true);

            // `title` is optional and never a reason to refuse (a stale client sends none); `created_by` is the session
            // user, stamped by the creator, and nothing in this body is read for it.
            $this->creator->create(
                $requestData['printer'],
                $requestData['xml'],
                $requestData['title'] ?? null,
                new DateTimeImmutable
            );

            $response->getBody()->write('ok');
			return $response;
        }
	}
}