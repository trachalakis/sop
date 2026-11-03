<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Domain\Entities\Printer;

class PrintersRepository extends EntityRepository
{
	public function persist(Printer $printer)
	{
        $this->getEntityManager()->persist($printer);
       	$this->getEntityManager()->flush();
	}

	public function delete(Printer $printer)
	{
        $this->getEntityManager()->remove($printer);
       	$this->getEntityManager()->flush();
	}

	/**
	 * Record a poll: stamp it, count it, and set `poll_counting_since` if this is the first.
	 *
	 * One UPDATE, because `poll_count` is the numerator of the mean-interval measurement that sets
	 * PrinterHealth::FRESHNESS_SECONDS: read-modify-write through the entity loses a count whenever two polls overlap,
	 * which inflates the mean and makes that threshold too lax. COALESCE keeps a stamp that is already set, so it is
	 * written once and never moved.
	 */
	public function recordPoll(Printer $printer, DateTimeImmutable $now): void
	{
		$this->getEntityManager()->getConnection()->executeStatement(
			'UPDATE printers
			    SET last_poll_at = :now,
			        poll_count = poll_count + 1,
			        poll_counting_since = COALESCE(poll_counting_since, :now)
			  WHERE id = :id',
			['now' => $now, 'id' => $printer->getId()],
			['now' => Types::DATETIMETZ_IMMUTABLE, 'id' => Types::INTEGER],
		);

		// The UPDATE bypassed the identity map, which still holds the old values. Nothing in production reads the
		// printer again after a poll, so this SELECT is not needed by any caller today: it is here so that "the entity
		// you passed holds what was written" is part of this method's contract rather than an accident of who calls
		// it, and a test holds that contract. One SELECT per poll per device is the price.
		$this->getEntityManager()->refresh($printer);
	}

	/**
	 * Active utility printers by name: the only printers a shopping ticket may be offered (never the till or the
	 * kitchen). A printer that is both utility and receipt is still a utility printer; that is the owner's flag.
	 *
	 * @return Printer[]
	 */
	public function findActiveUtility(): array
	{
		return $this->findBy(['isActive' => true, 'isUtilityPrinter' => true], ['name' => 'asc', 'id' => 'asc']);
	}
}
