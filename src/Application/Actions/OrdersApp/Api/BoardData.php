<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Services\Orders\OrderMoney;
use Application\Services\PermissionRule;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use Domain\Entities\Printer;
use Domain\Entities\Reservation;
use Domain\Entities\Table;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\ReservationsRepository;
use Domain\Repositories\TablesRepository;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /orders-app/api/data` and the page's props: the floor at a glance - one tile per OPEN table order, the free
 * tables with the bookings that could be linked when one is opened, and the active printers tickets route to.
 *
 * A tile is an open order (`status = OPEN`, on a table, not cancelled), ordered by table position then id; two open
 * orders on one table simply show as two tiles. Its state and overlays come from {@see OrderData::summaryOf()}, the
 * same helper the table screen uses. Money is integer cents; "now" is built in Athens.
 */
final class BoardData
{
    /** key => [label, path]; each shown only when the user may open the path ({@see PermissionRule::openable()}). */
    private const NAV = [
        'takeaway' => ['Take away', '/take-out/'],
        'home' => ['Αρχική', '/users-app/'],
        'reservations' => ['Κρατήσεις', '/reservations-app/'],
    ];

    public function __construct(
        private OrdersRepository $orders,
        private TablesRepository $tables,
        private PrintersRepository $printers,
        private ReservationsRepository $reservations,
        private UsersRepository $users,
        private PermissionRule $permissions,
        private ReservationLink $link,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payload());
    }

    /** @return array<string, mixed> */
    public function payload(?DateTimeImmutable $now = null): array
    {
        $now = HoursSupport::athens($now ?? HoursSupport::now());

        $tiles = [];
        $occupied = [];
        $attention = 0;
        foreach ($this->orders->findOpenTableOrders() as $order) {
            $money = OrderMoney::of($order);
            $summary = OrderData::summaryOf($order, $money);
            $table = $order->getTable();
            $occupied[$table->getId()] = true;
            if ($summary['state'] === 'attention') {
                $attention++;
            }
            $tiles[] = [
                'id' => $order->getId(),
                'table' => ['id' => $table->getId(), 'name' => $table->getName()],
                'state' => $summary['state'],
                'held' => $summary['held'],
                'partPaid' => $summary['partPaid'],
                'paidUp' => $summary['paidUp'],
                'adults' => $order->getAdults(),
                'children' => $order->getMinors(),
                'seatedAt' => HoursSupport::iso($order->getCreatedAt()),
                'total' => $money['total'],
                'paid' => $money['paid'],
            ];
        }

        $free = $this->freeTables($occupied, $now);

        $user = $this->sessionUser();

        return [
            'serverNow' => $now->format('c'),
            'user' => ['name' => $user?->getFullName() ?? ''],
            'nav' => $user === null ? [] : $this->nav($user),
            'summary' => ['open' => count($tiles), 'attention' => $attention, 'free' => count($free)],
            'orders' => $tiles,
            'freeTables' => $free,
            'printers' => array_map(
                static fn(Printer $p): array => ['id' => $p->getId(), 'name' => $p->getName(), 'isReceiptPrinter' => $p->getIsReceiptPrinter()],
                $this->printers->findBy(['isActive' => true], ['name' => 'asc', 'id' => 'asc']),
            ),
        ];
    }

    /**
     * @param array<int, true> $occupied table ids with an open order
     * @return list<array<string, mixed>>
     */
    private function freeTables(array $occupied, DateTimeImmutable $now): array
    {
        $window = $this->link->windowBookings($now);
        $today = $this->todaysBookings($now);

        $free = [];
        /** @var Table $table */
        foreach ($this->tables->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']) as $table) {
            if (isset($occupied[$table->getId()])) {
                continue;
            }
            $name = $table->getName();
            $candidates = ReservationLink::forTable($window, $name);
            $candidateIds = array_map(static fn(Reservation $r): int => $r->getId(), $candidates);

            $free[] = [
                'id' => $table->getId(),
                'name' => $name,
                'candidates' => array_map(static fn(Reservation $r): array => [
                    'id' => $r->getId(),
                    'name' => $r->getName(),
                    'time' => ReservationLink::time($r->getDateTime()),
                    'adults' => $r->getAdults(),
                    'children' => $r->getMinors(),
                    'hasTable' => $r->getTables() !== [],
                ], $candidates),
                'nextBooking' => $this->nextBooking($today, $name, $candidateIds, $now),
            ];
        }

        return $free;
    }

    /**
     * Today's (trading day) live bookings that are not held by an order, oldest first.
     *
     * @return list<Reservation>
     */
    private function todaysBookings(DateTimeImmutable $now): array
    {
        $start = ReportPeriod::tradingDayOf($now);
        $end = $start->modify('+1 day')->setTime(5, 0);
        $live = array_values(array_filter(
            $this->reservations->reservationsForTradingDay($start, $end),
            static fn(Reservation $r): bool => $r->getStatusEnum()->occupies(),
        ));
        $held = $this->link->heldIds($live);

        return array_values(array_filter($live, static fn(Reservation $r): bool => !isset($held[$r->getId()])));
    }

    /**
     * The earliest booking today that names this table, is not already offered as a candidate and starts after now.
     *
     * @param list<Reservation> $today
     * @param list<int> $candidateIds
     * @return array{time: string, name: string, people: int}|null
     */
    private function nextBooking(array $today, string $tableName, array $candidateIds, DateTimeImmutable $now): ?array
    {
        foreach ($today as $booking) {
            if (
                in_array($tableName, $booking->getTables(), true)
                && !in_array($booking->getId(), $candidateIds, true)
                && HoursSupport::athens($booking->getDateTime())->getTimestamp() > $now->getTimestamp()
            ) {
                return [
                    'time' => ReservationLink::time($booking->getDateTime()),
                    'name' => $booking->getName(),
                    'people' => $booking->getAdults() + $booking->getMinors(),
                ];
            }
        }

        return null;
    }

    private function sessionUser(): ?\Domain\Entities\User
    {
        $id = isset($_SESSION['user']) ? $_SESSION['user']->getId() : null;

        return $id === null ? null : $this->users->find($id);
    }

    /** @return list<array{key: string, label: string, href: string}> */
    private function nav(\Domain\Entities\User $user): array
    {
        $paths = array_map(static fn(array $link): string => $link[1], self::NAV);
        $openable = $this->permissions->openable($user, $paths);

        $nav = [];
        foreach (self::NAV as $key => [$label, $path]) {
            if (isset($openable[$key])) {
                $nav[] = ['key' => $key, 'label' => $label, 'href' => $path];
            }
        }

        return $nav;
    }
}
