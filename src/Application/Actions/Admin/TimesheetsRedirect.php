<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `/admin/scans/user?id=&date=` was the per-employee month table; the Timesheets page replaced it. Kept as a
 * redirect because the raw scans list and the user-orders page link to it, and so do bookmarks.
 *
 * Only what can be vouched for is carried over: a positive id that fits the column becomes `person`, and the
 * `YYYY-MM` head of a `YYYY-MM-DD` date becomes `month`. Anything else is dropped, so the Location is always built
 * from digits and the page opens its defaults rather than echoing a hand-edited query.
 */
final class TimesheetsRedirect
{
    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $id = $query['id'] ?? null;
        $date = $query['date'] ?? null;

        $params = [];
        $person = is_string($id) ? RouteId::from($id) : null;
        if ($person !== null) {
            $params['person'] = $person;
        }
        if (is_string($date) && preg_match('/\A(\d{4}-(?:0[1-9]|1[0-2]))-\d{2}\z/', $date, $m) === 1) {
            $params['month'] = $m[1];
        }

        $location = '/admin/timesheets' . ($params === [] ? '' : '?' . http_build_query($params));

        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
