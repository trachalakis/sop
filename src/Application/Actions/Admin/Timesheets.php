<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Timesheets\ListTimesheet;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Timesheets page: the Vue shell, with the read API's own payload embedded as props so the month is on screen
 * at first paint and the first fetch cannot disagree with it ({@see ListTimesheet::payload()} is the one builder).
 *
 * `?person=` and `?month=` choose the figures, so they are sanitised on the way in and never refused: a non-string
 * or out-of-range person is no person, and the builder itself opens the current month on any month it cannot use.
 * A stale or hand-edited link therefore opens the defaults rather than an error page.
 */
final class Timesheets
{
    public function __construct(
        private Twig $twig,
        private ListTimesheet $timesheets
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $person = $query['person'] ?? null;
        $month = $query['month'] ?? null;

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'timesheets',
            'pageTitle' => 'Ώρες εργασίας',
            'activeNavLink' => 'timesheets',
            'props' => $this->timesheets->payload(
                is_string($person) ? RouteId::from($person) : null,
                is_string($month) ? $month : null
            ),
        ]);
    }
}
