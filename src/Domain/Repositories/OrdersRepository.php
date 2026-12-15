<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Order;
use Doctrine\ORM\EntityRepository;
use Doctrine\DBAL\Types\Types;
use Application\Services\ReportSql;
use Doctrine\DBAL\ParameterType;

class OrdersRepository extends EntityRepository
{
	public function getNextTicketNumber(\DateTimeImmutable $now): int
	{
		// Day runs from 05:00 to 04:59 next day — same boundary used elsewhere
		$hour = (int) $now->format('H');
		$dayStart = $hour < 5
			? new \DateTimeImmutable($now->format('Y-m-d') . ' 05:00:00')
			: new \DateTimeImmutable($now->format('Y-m-d') . ' 05:00:00');

		if ($hour < 5) {
			$dayStart = (new \DateTimeImmutable($now->format('Y-m-d') . ' 05:00:00'))->modify('-1 day');
		}

		$max = $this->getEntityManager()->createQueryBuilder()
			->select('MAX(o.ticketNumber)')
			->from('Domain\Entities\Order', 'o')
			->where('o.createdAt >= :dayStart')
			->andWhere('o.table IS NULL')
			->setParameter('dayStart', $dayStart)
			->getQuery()
			->getSingleScalarResult();

		return ($max === null ? 0 : (int) $max) + 1;
	}

	/**
	 * One employee's own (staff) orders, cancelled ones left out, newest first, with their lines, options and items
	 * fetched in the same query.
	 *
	 * @return list<Order>
	 */
	public function findStaffOrdersWithEntries(\Domain\Entities\User $employee): array
	{
		return $this->getEntityManager()->createQueryBuilder()
			->select('o', 'e', 'x', 'i')
			->from(Order::class, 'o')
			->leftJoin('o.orderEntries', 'e')
			->leftJoin('e.orderEntryExtras', 'x')
			->leftJoin('e.menuItem', 'i')
			->where('o.employee = :employee')
			->andWhere('o.cancelledAt IS NULL')
			->setParameter('employee', $employee)
			->orderBy('o.createdAt', 'DESC')
			->addOrderBy('o.id', 'DESC')
			->getQuery()
			->getResult();
	}

	public function findActiveTableOrders(): array
	{
		return $this->getEntityManager()->createQueryBuilder()
			->select('o')
			->from('Domain\Entities\Order', 'o')
			->where('o.status = :status')
			->andWhere('o.table IS NOT NULL')
			->setParameter('status', 'OPEN')
			->orderBy('o.createdAt', 'desc')
			->getQuery()
			->getResult();
	}

	/**
	 * The orders the waiter board draws: OPEN, on a table, not cancelled, by table position then id. Their lines, the
	 * lines' extras and the payments are loaded in three queries so figuring a tile costs nothing more.
	 *
	 * @return Order[]
	 */
	public function findOpenTableOrders(): array
	{
		$em = $this->getEntityManager();
		$orders = $em->createQuery(
			'SELECT o, e FROM Domain\\Entities\\Order o JOIN o.table t LEFT JOIN o.orderEntries e '
			. "WHERE o.status = 'OPEN' AND o.cancelledAt IS NULL ORDER BY t.position ASC, o.id ASC, e.id ASC"
		)->getResult();
		if ($orders === []) {
			return [];
		}
		// Tables are primed on their own: Table maps no `orders` inverse side, so it cannot ride a fetch join.
		$em->createQuery('SELECT t FROM Domain\\Entities\\Table t WHERE t.id IN (SELECT IDENTITY(o2.table) FROM Domain\\Entities\\Order o2 WHERE o2 IN (:orders))')
			->setParameter('orders', $orders)->getResult();
		$em->createQuery('SELECT e, x FROM Domain\\Entities\\OrderEntry e LEFT JOIN e.orderEntryExtras x WHERE e.order IN (:orders)')
			->setParameter('orders', $orders)->getResult();
		$em->createQuery('SELECT o, p FROM Domain\\Entities\\Order o LEFT JOIN o.payments p WHERE o IN (:orders)')
			->setParameter('orders', $orders)->getResult();

		return $orders;
	}

	/** The open (not cancelled) order on a table, if any. */
	public function findOpenOrderOnTable(int $tableId): ?Order
	{
		return $this->getEntityManager()->createQuery(
			"SELECT o FROM Domain\\Entities\\Order o WHERE o.table = :table AND o.status = 'OPEN' AND o.cancelledAt IS NULL ORDER BY o.id ASC"
		)->setParameter('table', $tableId)->setMaxResults(1)->getOneOrNullResult();
	}

	public function findActiveTakeOutOrders(): array
	{
		return $this->getEntityManager()->createQueryBuilder()
			->select('o')
			->from('Domain\Entities\Order', 'o')
			->where('o.status = :status')
			->andWhere('o.table IS NULL')
			->setParameter('status', 'OPEN')
			->orderBy('o.createdAt', 'desc')
			->getQuery()
			->getResult();
	}

	/**
	 * KPI figures over orders created in [start, end), optionally only those on one menu: voided orders are counted in `orders`/`voidedCount` but never
	 * in the money or the paid/unpaid split. Empty (0-item) orders are excluded everywhere.
	 *
	 * @return array{orders:int, paidCount:int, unpaidCount:int, voidedCount:int, sales:float, notPaid:float, tradingDays:int}
	 */
	public function summaryAggregate(\DateTimeImmutable $start, \DateTimeImmutable $end, ?int $menuId): array
	{
		$menuSql = $menuId === null ? '' : 'AND ' . $this->onMenuPredicate('o', $menuId);
		$nonEmpty = $this->nonEmptyPredicate('o');
		$total = ReportSql::orderTotal('o');
		$paid = $this->paidPredicate('o');

		$sql = "SELECT
				count(*) AS orders,
				count(*) FILTER (WHERE voided) AS voided_count,
				count(*) FILTER (WHERE NOT voided AND paid) AS paid_count,
				count(*) FILTER (WHERE NOT voided AND NOT paid) AS unpaid_count,
				COALESCE(sum(total) FILTER (WHERE NOT voided AND paid), 0) AS sales,
				COALESCE(sum(total) FILTER (WHERE NOT voided AND NOT paid), 0) AS not_paid,
				count(DISTINCT trading_day) AS trading_days
			FROM (
				SELECT o.cancelled_at IS NOT NULL AS voided,
					{$paid} AS paid,
					{$total} AS total,
					((o.created_at AT TIME ZONE 'Europe/Athens') - interval '5 hours')::date AS trading_day
				FROM orders o
				WHERE o.created_at >= :start AND o.created_at < :end
					AND {$nonEmpty}
					{$menuSql}
			) t";

		$row = $this->window($sql, $start, $end)->fetchAssociative();

		return [
			'orders' => (int) $row['orders'],
			'paidCount' => (int) $row['paid_count'],
			'unpaidCount' => (int) $row['unpaid_count'],
			'voidedCount' => (int) $row['voided_count'],
			'sales' => (float) $row['sales'],
			'notPaid' => (float) $row['not_paid'],
			'tradingDays' => (int) $row['trading_days'],
		];
	}

	/**
	 * Window-wide counts (ignoring any menu filter): every order, and per given menu the orders that have a line from
	 * it. Voided orders count, empty ones do not. An order with lines from two menus counts under both.
	 *
	 * @param int[] $menuIds
	 * @return array{all:int, menus: array<int, int>}
	 */
	public function menuCounts(\DateTimeImmutable $start, \DateTimeImmutable $end, array $menuIds): array
	{
		$menuIds = array_values(array_unique(array_map('intval', $menuIds)));
		$nonEmpty = $this->nonEmptyPredicate('o');
		$columns = '';
		foreach ($menuIds as $i => $id) {
			$columns .= ', count(*) FILTER (WHERE ' . $this->onMenuPredicate('o', $id) . ") AS menu_{$i}";
		}
		$sql = "SELECT count(*) AS all_count{$columns}
			FROM orders o
			WHERE o.created_at >= :start AND o.created_at < :end
				AND {$nonEmpty}";

		$row = $this->window($sql, $start, $end)->fetchAssociative();
		$menus = [];
		foreach ($menuIds as $i => $id) {
			$menus[$id] = (int) $row["menu_{$i}"];
		}

		return ['all' => (int) $row['all_count'], 'menus' => $menus];
	}

	/**
	 * One page of list rows, newest first. Voided orders are included (flagged), empty ones are not.
	 *
	 * @return list<array{id:int, kind:string, tableName:?string, ticketNumber:?int, customerName:?string, waiter:?string,
	 *     adults:int, minors:int, items:int, total:float, paid:bool, voided:bool, createdAt:string}>
	 */
	public function summaryRows(\DateTimeImmutable $start, \DateTimeImmutable $end, ?int $menuId, int $limit, int $offset): array
	{
		$menuSql = $menuId === null ? '' : 'AND ' . $this->onMenuPredicate('o', $menuId);
		$nonEmpty = $this->nonEmptyPredicate('o');
		$total = ReportSql::orderTotal('o');
		$paid = $this->paidPredicate('o');

		$sql = "SELECT o.id, o.table_id IS NULL AS is_takeaway, tb.name AS table_name, o.ticket_number,
				(SELECT min(r.customer_name) FROM take_out_requests r WHERE r.order_id = o.id AND r.status = 'ACCEPTED') AS customer_name,
				u.full_name AS waiter, o.adults, o.minors,
				(SELECT COALESCE(sum(x.quantity), 0) FROM order_entries x WHERE x.order_id = o.id) AS items,
				{$total} AS total,
				{$paid} AS paid,
				o.cancelled_at IS NOT NULL AS voided,
				o.created_at
			FROM orders o
			LEFT JOIN tables tb ON tb.id = o.table_id
			LEFT JOIN users u ON u.id = o.user_id
			WHERE o.created_at >= :start AND o.created_at < :end
				AND {$nonEmpty}
				{$menuSql}
			ORDER BY o.created_at DESC, o.id DESC
			LIMIT :limit OFFSET :offset";

		$result = $this->getEntityManager()->getConnection()->executeQuery(
			$sql,
			['start' => $start, 'end' => $end, 'limit' => $limit, 'offset' => $offset],
			['start' => Types::DATETIMETZ_IMMUTABLE, 'end' => Types::DATETIMETZ_IMMUTABLE, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER]
		);

		$rows = [];
		foreach ($result->fetchAllAssociative() as $r) {
			$rows[] = [
				'id' => (int) $r['id'],
				'kind' => $r['is_takeaway'] ? 'takeaway' : 'table',
				'tableName' => $r['table_name'],
				'ticketNumber' => $r['ticket_number'] === null ? null : (int) $r['ticket_number'],
				'customerName' => $r['customer_name'],
				'waiter' => $r['waiter'],
				'adults' => (int) $r['adults'],
				'minors' => (int) $r['minors'],
				'items' => (int) $r['items'],
				'total' => (float) $r['total'],
				'paid' => (bool) $r['paid'],
				'voided' => (bool) $r['voided'],
				'createdAt' => (new \DateTimeImmutable($r['created_at']))->setTimezone(new \DateTimeZone('Europe/Athens'))->format(DATE_ATOM),
			];
		}

		return $rows;
	}

	/**
	 * When the first order in the database was created, or null when there is none. One index read
	 * (`orders.created_at` is indexed); the back-office Orders page takes its custom-range floor from it.
	 */
	public function earliestCreatedAt(): ?\DateTimeImmutable
	{
		$value = $this->getEntityManager()->getConnection()->fetchOne('SELECT min(created_at) FROM orders');

		return $value === null || $value === false ? null : new \DateTimeImmutable((string) $value);
	}

	/** An order with at least one unit: an order whose every line was cancelled down to quantity 0 is empty too. */
	private function nonEmptyPredicate(string $orderAlias): string
	{
		return "EXISTS (SELECT 1 FROM order_entries x WHERE x.order_id = {$orderAlias}.id AND x.quantity > 0)";
	}

	/**
	 * An order is "on" a menu when ANY of its lines is an item of that menu -- Reports' own rule for its menu filter
	 * (`ReportService`), so the two screens agree on which orders a menu holds. The order is kept whole.
	 */
	private function onMenuPredicate(string $orderAlias, int $menuId): string
	{
		return "EXISTS (SELECT 1 FROM order_entries me JOIN menu_items mi ON mi.id = me.menu_item_id"
			. " JOIN menu_sections ms ON ms.id = mi.menu_section_id"
			. " WHERE me.order_id = {$orderAlias}.id AND ms.menu_id = " . $menuId . ')';
	}

	/** SQL of `Order::isPaid()`: every entry is flagged paid or has a line total of 0. */
	private function paidPredicate(string $orderAlias): string
	{
		return "NOT EXISTS (SELECT 1 FROM order_entries e WHERE e.order_id = {$orderAlias}.id AND e.is_paid = false AND "
			. ReportSql::lineTotal('e') . ' <> 0)';
	}

	private function window(string $sql, \DateTimeImmutable $start, \DateTimeImmutable $end): \Doctrine\DBAL\Result
	{
		return $this->getEntityManager()->getConnection()->executeQuery(
			$sql,
			['start' => $start, 'end' => $end],
			['start' => Types::DATETIMETZ_IMMUTABLE, 'end' => Types::DATETIMETZ_IMMUTABLE]
		);
	}

	public function persist(Order $order)
	{
		$this->getEntityManager()->persist($order);
	   	$this->getEntityManager()->flush();
	}

	public function delete(Order $order)
	{
		$this->getEntityManager()->remove($order);
	   	$this->getEntityManager()->flush();
	}
}