<?php

declare(strict_types=1);

namespace Application\Actions\TakeOutApp;

use Application\Actions\TakeOutApp\Api\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Homepage
{
    public function __construct(private Twig $twig, private ListData $data) {}

    public function __invoke(Request $request, Response $response)
    {
        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'take-out',
            'pageTitle' => 'Take-away',
            'props' => $this->data->payload(),
        ]);
    }
}
