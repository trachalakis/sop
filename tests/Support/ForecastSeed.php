<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Table;
use Ramsey\Uuid\Uuid;
use Tests\Functional\MenuEntitiesTest;

/**
 * Fixtures for the Forecast tests. Orders and reservations go in through raw SQL (the forecast never hydrates them
 * and a history is dozens of rows); menu items through the shared entity helpers. Times are Athens wall clock.
 */
final class ForecastSeed
{
    private Connection $db;
    private ?int $tableId = null;

    public function __construct(private EntityManager $em)
    {
        $this->db = $em->getConnection();
    }

    public static function at(string $athens): DateTimeImmutable
    {
        return new DateTimeImmutable($athens, new DateTimeZone('Europe/Athens'));
    }

    public function section(string $name, int $position = 1): MenuSection
    {
        $section = MenuEntitiesTest::makeSection($this->em, MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3))), $name, $position);
        $this->em->flush();

        return $section;
    }

    public function item(MenuSection $section, string $name, float $price = 5.0, bool $drink = false, bool $active = true): MenuItem
    {
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name, $price);
        $item->setIsDrink($drink);
        $item->setIsActive($active);
        $this->em->flush();

        return $item;
    }

    public function tableId(): int
    {
        if ($this->tableId === null) {
            $table = new Table();
            $table->setName('F' . bin2hex(random_bytes(3)));
            $table->setPosition(1);
            $table->setIsActive(true);
            $this->em->persist($table);
            $this->em->flush();
            $this->tableId = $table->getId();
        }

        return $this->tableId;
    }

    /**
     * One order. `$lines` are [menu item, quantity, unit price, weight grams|null].
     *
     * @param list<array{0:MenuItem, 1:int, 2:float, 3?:?int}> $lines
     */
    public function order(string $athensAt, bool $atTable, int $adults, array $lines, ?string $cancelledAt = null, int $minors = 0): int
    {
        $id = (int) $this->db->fetchOne(
            "INSERT INTO orders (uuid, created_at, status, table_id, adults, minors, notes, cancelled_at)
             VALUES (:uuid, CAST(:at AS timestamptz), 'PAID', :table, :adults, :minors, '', CAST(:cancelled AS timestamptz))
             RETURNING id",
            [
                'uuid' => Uuid::uuid4()->toString(),
                'at' => self::at($athensAt)->format('Y-m-d H:i:sP'),
                'table' => $atTable ? $this->tableId() : null,
                'adults' => $adults,
                'minors' => $minors,
                'cancelled' => $cancelledAt === null ? null : self::at($cancelledAt)->format('Y-m-d H:i:sP'),
            ]
        );
        foreach ($lines as $line) {
            $this->db->executeStatement(
                'INSERT INTO order_entries (quantity, order_id, menu_item_id, menu_item_price, weight, is_paid, discount, notes, family, timing)
                 VALUES (:q, :o, :m, :p, :w, true, 0, \'\', 1, 1)',
                ['q' => $line[1], 'o' => $id, 'm' => $line[0]->getId(), 'p' => $line[2], 'w' => $line[3] ?? null]
            );
        }

        return $id;
    }

    /** `$count` identical orders, one minute apart from `$athensAt`. */
    public function orders(int $count, string $athensAt, bool $atTable, int $adults, array $lines): void
    {
        $at = self::at($athensAt);
        for ($i = 0; $i < $count; $i++) {
            $this->order($at->modify("+{$i} minutes")->format('Y-m-d H:i:s'), $atTable, $adults, $lines);
        }
    }

    public function reservation(string $athensDateTime, string $athensCreatedAt, int $adults, int $minors = 0, string $status = 'pending'): void
    {
        $this->db->executeStatement(
            "INSERT INTO reservations (adults, minors, created_at, name, date_time, telephone_number, status)
             VALUES (:a, :m, CAST(:c AS timestamptz), 'Forecast test', CAST(:d AS timestamptz), '', :s)",
            [
                'a' => $adults,
                'm' => $minors,
                'c' => self::at($athensCreatedAt)->format('Y-m-d H:i:sP'),
                'd' => self::at($athensDateTime)->format('Y-m-d H:i:sP'),
                's' => $status,
            ]
        );
    }

    /** Forget every excluded day (inside the test's transaction), so exact assertions see only the test's own. */
    public function clearExcluded(): void
    {
        $this->db->executeStatement('DELETE FROM forecast_excluded_days');
    }
}
