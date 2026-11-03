<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Attendance\ListAttendance;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Who's working page: the Vue shell, with the read API's own payload embedded as props so the day is on screen
 * at first paint and the first fetch cannot disagree with it ({@see ListAttendance::payload()} is the one builder).
 *
 * `?day=` chooses the figures, so it is sanitised on the way in and never refused: a non-string is no day, and the
 * builder itself opens today on any day it cannot use. A stale or hand-edited link therefore opens today rather
 * than an error page.
 */
final class Attendance
{
    public function __construct(
        private Twig $twig,
        private ListAttendance $attendance
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $day = $request->getQueryParams()['day'] ?? null;

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'attendance',
            'pageTitle' => 'Ποιος δουλεύει',
            'activeNavLink' => 'attendance',
            'props' => $this->attendance->payload(is_string($day) ? $day : null),
        ]);
    }
}
