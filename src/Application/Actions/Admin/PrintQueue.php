<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\PrintQueue\ListJobs;
use Domain\Repositories\PrintJobsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The print queue page: the Vue shell, with the API's own payload embedded as props so the list, the chip counts and
 * the printers' health are there on first paint (spec 2026-11-02-print-queue-page 1.1).
 *
 * It takes the legacy path, like the Printers page: the new page **is** `/admin/print-jobs`, and the legacy list,
 * update and delete actions are deleted rather than left to redirect.
 *
 * The props are the default chip's. `?chip=` and `?job=` are read by the Vue section, which refetches for any other
 * chip; embedding the default keeps first paint and the first poll from disagreeing without this action having to
 * parse a query the endpoint already sanitises.
 */
final class PrintQueue
{
    public function __construct(
        private Twig $twig,
        private ListJobs $jobs
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'print-queue',
            'pageTitle' => 'Ουρά εκτύπωσης',
            'activeNavLink' => 'printJobs',
            'props' => $this->jobs->payload(PrintJobsRepository::DEFAULT_CHIP),
        ]);
    }
}
