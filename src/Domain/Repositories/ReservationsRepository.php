<?php

declare(strict_types=1);

namespace Domain\Repositories;

use Domain\Entities\Reservation;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;

class ReservationsRepository extends EntityRepository
{
	public function findByDate(\Datetime $date)
	{
		$qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('r')
            ->from(Reservation::class, 'r')
            ->andWhere(
                $qb->expr()->eq('DATE(r.dateTime)', ':date')
            )
            ->orderBy('r.dateTime', 'asc')
            ->setParameter(':date', $date->format('Y-m-d'));

        return $qb->getQuery()->getResult();
	}

	/**
	 * The bookings of one trading day: `date_time` in the half-open window [$start, $end), oldest first (ties by id).
	 * The bounds bind as instants WITH their offset, so the window is right whatever zone PHP and PostgreSQL run in.
	 *
	 * @return Reservation[]
	 */
	public function reservationsForTradingDay(DateTimeImmutable $start, DateTimeImmutable $end): array
	{
		return $this->getEntityManager()->createQueryBuilder()
			->select('r')
			->from(Reservation::class, 'r')
			->where('r.dateTime >= :start')
			->andWhere('r.dateTime < :end')
			->orderBy('r.dateTime', 'asc')
			->addOrderBy('r.id', 'asc')
			->setParameter('start', $start, Types::DATETIMETZ_IMMUTABLE)
			->setParameter('end', $end, Types::DATETIMETZ_IMMUTABLE)
			->getQuery()
			->getResult();
	}

/** Lower case with the Greek accents folded away, so «Μαρια» finds «Μαρία» (the database has no `unaccent`). */
	private const FOLD = "translate(lower(%s), 'άέήίόύώϊϋΐΰς', 'αεηιουωιυιυσ')";

	/**
	 * Every booking, of any day or status, whose name contains `$text` (case and accents ignored) or whose telephone
	 * number contains `$digits` (compared digits to digits, so spaces, dashes and a `+` do not matter; pass '' for a
	 * query with no usable number). Latest booking first.
	 *
	 * @return array{total: int, rows: Reservation[]}
	 */
	public function search(string $text, string $digits, int $limit): array
	{
		$db = $this->getEntityManager()->getConnection();
		$where = sprintf(self::FOLD, 'name') . " LIKE '%' || " . sprintf(self::FOLD, 'CAST(:text AS text)') . " || '%' ESCAPE '\\'"
			. " OR (:digits <> '' AND regexp_replace(telephone_number, '[^0-9]', '', 'g') LIKE '%' || :digits || '%')";
		$params = ['text' => addcslashes($text, '\\%_'), 'digits' => $digits];

		$total = (int) $db->fetchOne("SELECT count(*) FROM reservations WHERE {$where}", $params);
		$ids = $total === 0 ? [] : $db->fetchFirstColumn(
			"SELECT id FROM reservations WHERE {$where} ORDER BY date_time DESC, id DESC LIMIT " . max(1, $limit),
			$params
		);

		$byId = [];
		foreach ($ids === [] ? [] : $this->findBy(['id' => $ids]) as $reservation) {
			$byId[$reservation->getId()] = $reservation;
		}
		$rows = [];
		foreach ($ids as $id) {
			if (isset($byId[(int) $id])) {
				$rows[] = $byId[(int) $id];
			}
		}

		return ['total' => $total, 'rows' => $rows];
	}

	public function persist(Reservation $reservation)
	{
		$this->getEntityManager()->persist($reservation);
	   	$this->getEntityManager()->flush();
	}

	public function delete(Reservation $reservation)
	{
		$this->getEntityManager()->remove($reservation);
	   	$this->getEntityManager()->flush();
	}
}