<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\PrintJobsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class UpdatePrintJob
{
    public function __construct(
        private PrintersRepository $printersRepository,
        private PrintJobsRepository $printJobsRepository,
        private Twig $twig
    ) {
    }

	public function __invoke(Request $request, Response $response)
	{
		$printJob = $this->printJobsRepository->find($request->getQueryParams()['id']);

		if ($request->getMethod() == 'POST') {
            $requestData = $request->getParsedBody();

            $status = PrintJobStatus::from($requestData['status']);
            if ($status === PrintJobStatus::failed && $printJob->getStatus() !== PrintJobStatus::failed->value) {
                // A hand-settable `failed` is a failure too, and `/admin/print-jobs` shows a failure for seven days
                // after it failed, so the stamp is taken here rather than left null by a writer that only remembered
                // the status. Re-saving a row that is already failed keeps the original stamp: the job failed once.
                $printJob->markFailed(new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
            } elseif ($status === PrintJobStatus::pending && $printJob->getStatus() !== PrintJobStatus::pending->value) {
                // Setting the status alone left `attempts` at the ceiling, so the next poll failed the job again and
                // this form did nothing. A job that is already pending is left as it is: re-saving the form over one
                // that is in flight must not zero its `last_attempted_at` and have it handed out twice.
                $printJob->requeue();
            } else {
                $printJob->setStatus($status);
            }
            $printJob->setPrinter($requestData['printer']);

            $this->printJobsRepository->persist($printJob);

            return $response->withHeader('Location', '/admin/print-jobs')->withStatus(302);
    	}

        $printers = $this->printersRepository->findBy([], ['name' => 'asc']);
		return $this->twig->render(
            $response,
            'admin/update_print_job.twig', 
            [
                'printJob' => $printJob,
                'printers' => $printers,
                'statuses' => PrintJobStatus::cases()
            ]
        );
	}
}