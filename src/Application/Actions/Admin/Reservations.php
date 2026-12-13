<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Reservations\ListData;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The back-office Reservations page (`?date=YYYY-MM-DD`, today when absent): one day's bookings as a simple list,
 * each of which can be deleted -- nothing else is editable here (the Reservations app owns every other change). Props = the API's own payload.
 */
final class Reservations
{
    public function __construct(private Twig $twig, private ListData $data)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $date = $request->getQueryParams()['date'] ?? null;

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'reservations',
            'pageTitle' => 'Κρατήσεις',
            'activeNavLink' => 'reservations',
            'props' => $this->data->payload(is_string($date) ? $date : null),
        ]);
    }
}
