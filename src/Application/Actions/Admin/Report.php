<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Datetime;
use DateTimeImmutable;
use Application\Services\OrdersReportService;
use Application\Services\ScansReportService;
use Domain\Repositories\ScansRepository;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Doctrine\Common\Collections\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Report
{
    public function __construct(
        private MenuSectionsRepository $menuSectionsRepository,
        private MenusRepository $menusRepository,
        private OrdersRepository $ordersRepository,
        private OrdersReportService $ordersReportService,
        private ScansReportService $scansReportService,
        private ScansRepository $scansRepository,
        private Twig $twig
    ) {
    }

	public function __invoke(Request $request, Response $response)
	{
		$ordersRepository = $this->ordersRepository;
		$queryParams = $request->getQueryParams();
		$filter = $queryParams['filter'] ?? null;

        if (!empty($filter['start']) && !empty($filter['end'])) {
	        $start = new Datetime($filter['start']);
	        $end = new Datetime($filter['end']);
	    } else if (!empty($filter['start']) && empty($filter['end'])){
            $start = new Datetime($filter['start'] . ' 05:00');
            $end = (clone $start)->add(new \DateInterval('PT21H'));
        } else if ((new Datetime())->format('G') <= 4) {
            $start = new Datetime('yesterday 05:00');
            $end = (clone $start)->add(new \DateInterval('PT21H'));
        } else {
            $start = new Datetime('today 05:00');
            $end = (clone $start)->add(new \DateInterval('PT21H'));
        }

        $start = DateTimeImmutable::createFromMutable($start);
        $end = DateTimeImmutable::createFromMutable($end);

	    $criteria = new Criteria;
        $criteria->andWhere(Criteria::expr()->gte('createdAt', $start));
	    $criteria->andWhere(Criteria::expr()->lte('createdAt', $end));
        // A whole-order cancel is not a sale (it would otherwise reach the hourly counts and the mean below too).
        $criteria->andWhere(Criteria::expr()->isNull('cancelledAt'));
        $orders = $ordersRepository->matching($criteria->orderBy(['createdAt' => 'asc']));

        if (isset($filter['service']) && $filter['service'] == 'lunch') {
            $orders = $orders->filter(function ($order) {
                return $order->getCreatedAt()->format('G') < 18;
            });
        }

        if (isset($filter['service']) && $filter['service'] == 'dinner') {
            $orders = $orders->filter(function ($order) {
                return $order->getCreatedAt()->format('G') >= 18;
            });
        }

        if (!empty($filter['menu'])) {
            $menuId = (int) $filter['menu'];
            $orders = $orders->filter(function ($order) use ($menuId) {
                foreach ($order->getOrderEntries() as $entry) {
                    $menuItem = $entry->getMenuItem();
                    if ($menuItem !== null) {
                        return $menuItem->getMenuSection()->getMenu()->getId() === $menuId;
                    }
                }
                return false;
            });
        }

        $activeMenus = $this->menusRepository->findBy(['isActive' => true], ['name' => 'asc']);

        $report = $this->ordersReportService->buildReport($orders, $end);

        $sales          = $report['sales'];
        $salesTakeAway  = $report['salesTakeAway'];
        $coversAdults   = $report['coversAdults'];
        $coversMinors   = $report['coversMinors'];
        $totalWeight    = $report['totalWeight'];
        $foodCost       = $report['foodCost'];
        $discountsTotal    = $report['discountsTotal'];
        $cancellationsCost = $report['cancellationsCost'];
        $waiterStats       = $report['waiterStats'];
        $menuSections   = $report['menuSections'];
        $servedPlates   = $report['servedPlates'];
        $servedDrinks   = $report['servedDrinks'];
        $servedMenuItems = $servedPlates + $servedDrinks;

        // Group the section breakdown by the menu each section belongs to so
        // the template can render one block per menu instead of a flat list.
        $menuBreakdown = [];
        foreach ($menuSections as $section) {
            $menu      = $section['menuSection']->getMenu();
            $menuId    = $menu->getId();
            $menuBreakdown[$menuId] ??= [
                'menu'     => $menu,
                'sections' => [],
                'count'    => 0,
                'sales'    => 0.0,
            ];
            $menuBreakdown[$menuId]['sections'][] = $section;
            $menuBreakdown[$menuId]['count']     += $section['count'];
            $menuBreakdown[$menuId]['sales']     += $section['sales'];
        }
        uasort($menuBreakdown, fn ($a, $b) => strcmp($a['menu']->getName(), $b['menu']->getName()));

        $coversPerHourData = [];
        $ordersPerHourData = [];
        $salesPerHourData  = [];

        foreach ($orders as $order) {
            $hour = $order->getCreatedAt()->format('G');
            if (isset($ordersPerHourData[$hour])) {
                $ordersPerHourData[$hour] += 1;
                $coversPerHourData[$hour] += $order->getAdults() + $order->getMinors();
                $salesPerHourData[$hour]  += $order->getPrice();
            } else {
                $ordersPerHourData[$hour] = 1;
                $coversPerHourData[$hour] = $order->getAdults() + $order->getMinors();
                $salesPerHourData[$hour]  = $order->getPrice();
            }
        }

        $chartLabels = array_keys($ordersPerHourData);
        sort($chartLabels);

        ksort($coversPerHourData);
        ksort($salesPerHourData);
        ksort($ordersPerHourData);

        $start = DateTime::createFromImmutable($start);
        $end = DateTime::createFromImmutable($end);

        $criteria = new Criteria;
        $criteria->andWhere(Criteria::expr()->gte('checkIn', $start));
	    $criteria->andWhere(Criteria::expr()->lte('checkIn', $end));
        $scans = $this->scansRepository->matching($criteria);

        $scansReport     = $this->scansReportService->buildReport($scans);
        $manHours        = $scansReport['manHours'];
        $manMinutes      = $scansReport['manMinutes'];
        $manSeconds      = $scansReport['manSeconds'];
        $salaries        = $scansReport['salaries'];
        $salariesPerRole = $scansReport['salariesPerRole'];

        /*** Statistics ***/
        $standardDeviation = 0;
        if (count($orders) > 10) {
            $salesMean = $sales / count($orders);
            $squaresSum = 0;
            foreach($orders as $order) {
                $squaresSum += ($order->getPrice() - $salesMean) ** 2;
            }
            $standardDeviation = round(sqrt($squaresSum / (count($orders) - 1)), 2);
        }

        $oneYearAgo = (clone $start)->sub(new \DateInterval('P1Y'));

        return $this->twig->render(
            $response,
            'admin/report.twig',
            [
                'filter' => $filter,
            	'start'=> $start,
                'end' => $end,
                'previousDay' => (clone $start)->sub(new \DateInterval('P1D')),
                'nextDay' => (clone $start)->add(new \DateInterval('P1D')),
            	'orders' => $orders,
            	'sales' => $sales,
            	'salesTakeAway' => $salesTakeAway,
            	'coversAdults' => $coversAdults,
            	'coversMinors' => $coversMinors,
                'totalWeight' => $totalWeight,
                'discountsTotal' => $discountsTotal,
                'cancellationsCost' => $cancellationsCost,
                'waiterStats' => $waiterStats,
                'menuSections' => $menuSections,
                'menuBreakdown' => $menuBreakdown,

                'manHours' => $manHours,
                'manMinutes' => $manMinutes,
                'manSeconds' => $manSeconds,

                'salaries' => $salaries,
                'salariesPerRole' => $salariesPerRole,

                'ordersPerHourData' => $ordersPerHourData,
                'coversPerHourData' => $coversPerHourData,
                'salesPerHourData' => $salesPerHourData,
                'chartLabels' => $chartLabels,

                'oneYearAgo' => $oneYearAgo,

                'standardDeviation' => $standardDeviation,

                'foodCost' => $foodCost,

                'servedMenuItems' => $servedMenuItems,
                'servedPlates' => $servedPlates,
                'servedDrinks' => $servedDrinks,

                'activeMenus' => $activeMenus,
            ]
        );
	}
}
