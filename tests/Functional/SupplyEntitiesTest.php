<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Enums\SupplyUnit;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class SupplyEntitiesTest extends DatabaseTestCase
{
    public static function makeGroup(EntityManager $em, string $name, int $position = 1): SupplyGroup
    {
        $group = new SupplyGroup();
        $group->setName($name);
        $group->setPosition($position);
        $em->persist($group);
        return $group;
    }

    public static function makeSupplier(EntityManager $em, string $name): Supplier
    {
        $supplier = new Supplier();
        $supplier->setName($name);
        $em->persist($supplier);
        return $supplier;
    }

    public static function makeSupply(EntityManager $em, SupplyGroup $group, string $name, float $price = 1.0): Supply
    {
        $supply = new Supply();
        $supply->setName($name);
        $supply->setPrice($price);
        $supply->setPriceUnit(SupplyUnit::kg);
        $supply->setSupplyGroup($group);
        $supply->setIsActive(true);
        $supply->setCustomFields([]);
        $em->persist($supply);
        return $supply;
    }

    public function test_supply_round_trips_note_unit_and_backups(): void
    {
        $group = self::makeGroup($this->em, 'Group ' . bin2hex(random_bytes(3)));
        $a = self::makeSupplier($this->em, 'Supplier A ' . bin2hex(random_bytes(3)));
        $b = self::makeSupplier($this->em, 'Supplier B ' . bin2hex(random_bytes(3)));
        $supply = self::makeSupply($this->em, $group, 'Supply ' . bin2hex(random_bytes(3)));
        $supply->setNote('5 L');
        $supply->setPriceUnit(SupplyUnit::crate);
        $supply->setSupplier($a);
        $supply->setBackupSuppliers(new ArrayCollection([$b]));
        $this->em->flush();
        [$supplyId, $aId, $bId] = [$supply->getId(), $a->getId(), $b->getId()];
        $this->em->clear();

        $reloaded = $this->em->find(Supply::class, $supplyId);
        $this->assertSame('5 L', $reloaded->getNote());
        $this->assertSame('crate', $reloaded->getPriceUnit());
        $this->assertSame($aId, $reloaded->getSupplier()->getId());
        $this->assertSame([$bId], array_map(fn(Supplier $s) => $s->getId(), $reloaded->getBackupSuppliers()->toArray()));
    }

    public function test_supplier_contact_fields_round_trip(): void
    {
        $supplier = self::makeSupplier($this->em, 'Supplier ' . bin2hex(random_bytes(3)));
        $supplier->setContactPerson('Μανώλης');
        $supplier->setTelephone('2821000000');
        $supplier->setEmail('a@b.gr');
        $supplier->setDeliveryDays([1, 3, 5]);
        $supplier->setNote('Ελάχιστη €80');
        $this->em->flush();
        $id = $supplier->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Supplier::class, $id);
        $this->assertSame('Μανώλης', $reloaded->getContactPerson());
        $this->assertSame('2821000000', $reloaded->getTelephoneNumber());
        $this->assertSame('a@b.gr', $reloaded->getEmail());
        $this->assertSame([1, 3, 5], $reloaded->getDeliveryDays());
        $this->assertSame('Ελάχιστη €80', $reloaded->getNote());
    }

    public function test_supplier_without_delivery_days_returns_an_empty_array(): void
    {
        $supplier = self::makeSupplier($this->em, 'Supplier ' . bin2hex(random_bytes(3)));
        $this->em->flush();
        $id = $supplier->getId();
        $this->em->clear();

        $this->assertSame([], $this->em->find(Supplier::class, $id)->getDeliveryDays());
    }

    public function test_graphql_supply_unit_is_the_raw_value(): void
    {
        $group = self::makeGroup($this->em, 'Group ' . bin2hex(random_bytes(3)));
        $supply = self::makeSupply($this->em, $group, 'GQL supply ' . bin2hex(random_bytes(3)));
        $supply->setPriceUnit(SupplyUnit::crate);
        $this->em->flush();
        $id = $supply->getId();
        $this->em->clear();

        $result = GraphQL::executeQuery(new Schema(['query' => new AdminQueryType()]), '{ supplies { id unit } }', null, $this->container)->toArray();

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $row = array_values(array_filter($result['data']['supplies'], fn($s) => $s['id'] === (string) $id))[0];
        $this->assertSame('crate', $row['unit']);
    }
}
