<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Domain\Repositories\ScansRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Scans
{
	public function __construct(private Twig $twig, private ScansRepository $scansRepository)
	{
	}

	public function __invoke(Request $request, Response $response)
	{
		$queryParams = $request->getQueryParams();
		if (empty($queryParams['date'])) {
			$date = new \Datetime();
			if ($date->format('G') <= 6) {
				$date = new \Datetime('yesterday');
			}
		} else {
			$date = new \Datetime($queryParams['date']);
		}

		$scans = $this->scansRepository->findCheckInsByDate($date);

		// Worked time comes from Scan::getMinutes() (whole days included; an open shift has none yet), the same
		// figure ScansReportService sums. Seconds are dropped per scan, so the triple's seconds are always 0.
		$totalMinutes = 0;
		$salariesTotal = 0;
		foreach ($scans as $scan) {
			$scanMinutes = $scan->getMinutes();

			if ($scanMinutes === null) {
				continue;
			}

			$totalMinutes += $scanMinutes;
			$salariesTotal += $scan->getSalary();
		}

		$hours = intdiv($totalMinutes, 60);
		$minutes = $totalMinutes % 60;
		$seconds = 0;

		return $this->twig->render(
			$response,
			'admin/scans.twig',
			[
				'scans' => $scans,
				'date' => $date,
				'prev' => (clone $date)->sub(new \DateInterval('P1D')),
				'next' => (clone $date)->add(new \DateInterval('P1D')),
				'hours' => $hours,
                'minutes' => $minutes,
                'seconds' => $seconds,
                'salariesTotal' => $salariesTotal
			]
		);
	}
}