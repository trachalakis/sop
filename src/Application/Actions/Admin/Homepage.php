<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The back office opens on the Reports page.
 *
 * This used to render a dashboard of its own -- today's KPIs, the recent orders, the upcoming reservations, a
 * floor plan, the printer queue, the top items and an activity feed. The owner retired it in favour of Reports;
 * `admin/homepage.twig` went with it, and the floor plan, reservations, printer queue and activity feed now
 * exist on no back-office screen.
 *
 * A redirect rather than rendering `Reports` here, so the section has **one** home: it keeps its state in the
 * URL (`?view=&period=&from=&to=&menu=&waiter=`), and serving it from two paths would let a period click turn
 * `/admin/` into a second bookmarkable address for the same screen. The house icon on the legacy admin pages
 * points at `/admin/` and so lands here, which is the point.
 */
final class Homepage
{
    public function __invoke(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', '/admin/reports')->withStatus(302);
    }
}
