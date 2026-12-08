<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp;

use Application\Actions\OrdersApp\Api\BoardData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Homepage
{
    public function __construct(private Twig $twig, private BoardData $data)
    {
    }

    public function __invoke(Request $request, Response $response)
    {
        return $this->twig->render($response, 'users_app/app_skeleton.twig', [
            'section' => 'orders',
            'pageTitle' => 'Παραγγελίες',
            'props' => $this->data->payload(),
        ]);
    }
}
