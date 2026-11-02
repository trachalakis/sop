<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Domain\Repositories\ScansRepository;
use Domain\Entities\User;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class UserScans
{
    public function __construct(
        private ScansRepository $scansRepository,
        private Twig $twig,
        private UsersRepository $usersRepository
    ) {
    }

	public function __invoke(Request $request, Response $response)
	{
		$user = $this->usersRepository->find($request->getQueryParams()['id']);

		$queryParams = $request->getQueryParams();
        if (empty($queryParams['date'])) {
            $date = new \Datetime;
        } else {
            $date = new \Datetime($queryParams['date']);
        }
        $startOfMonth = (clone $date)->modify('first day of this month');
        $endOfMonth = (clone $date)->modify('first day of next month');
        $interval = new \DateInterval('P1D');
        $period = new \DatePeriod($startOfMonth, $interval, $endOfMonth);

        $scans = $this->scansRepository->findUserScans($user, $period);

        // Worked time comes from Scan::getMinutes() (whole days included). An open shift has no span yet: skip it,
        // as ScansReportService does - getInterval() is null for it and used to be dereferenced here (a 500).
        $totalMinutes = 0;
        foreach ($scans as $scan) {
            $scanMinutes = $scan->getMinutes();

            if ($scanMinutes === null) {
                continue;
            }

            $totalMinutes += $scanMinutes;
        }

        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;
        $seconds = 0;

		return $this->twig->render(
            $response,
            'admin/user_scans.twig',
            [
                'user' => $user,
                'scans' => $scans,
                'startOfMonth' => $startOfMonth,
                'prev' => (clone $startOfMonth)->modify('first day of previous month'),
                'next' => (clone $startOfMonth)->modify('first day of next month'),
                'hours' => $hours,
                'minutes' => $minutes,
                'seconds' => $seconds,
            ]
        );
	}
}