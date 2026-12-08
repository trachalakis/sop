<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryExtra;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\Printer;
use Domain\Entities\Reservation;
use Domain\Entities\Role;
use Domain\Entities\Table;
use Domain\Entities\User;
use Domain\Enums\MenuType;
use Domain\Enums\PrinterType;
use Ramsey\Uuid\Uuid;
use Tests\Functional\MenuEntitiesTest;
use Tests\Functional\StaffEntitiesTest;

/** Seeding helpers shared by the waiter Orders app tests. Everything is created inside the test's rolled-back transaction. */
trait OrdersFixtures
{
    protected function athens(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, HoursSupport::zone());
    }

    protected function waiter(string $name = 'Wendy Waiter', array $roleNames = ['webmaster']): User
    {
        $roles = [];
        foreach ($roleNames as $roleName) {
            $roles[] = $this->em->getRepository(Role::class)->findOneBy(['name' => $roleName])
                ?? StaffEntitiesTest::makeRole($this->em, $roleName, ucfirst($roleName));
        }
        $user = StaffEntitiesTest::makeUser($this->em, $name, 'w-' . bin2hex(random_bytes(4)) . '@example.test', $roles);
        $_SESSION['user'] = $user;

        return $user;
    }

    protected function table(string $prefix = 'T', bool $active = true, int $position = 9000): Table
    {
        $table = new Table();
        $table->setName($prefix . bin2hex(random_bytes(3)));
        $table->setPosition($position);
        $table->setIsActive($active);
        $this->em->persist($table);
        $this->em->flush();

        return $table;
    }

    protected function printer(bool $active = true, bool $receipt = false): Printer
    {
        $printer = new Printer();
        $printer->setName('oa-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter($receipt);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    /** The live "Default" menu (the one the app reads), created when this install has none. */
    protected function defaultMenu(): Menu
    {
        $menu = $this->em->getRepository(Menu::class)->findOneBy(['name' => 'Default']);
        if ($menu === null) {
            $menu = MenuEntitiesTest::makeMenu($this->em, 'x');
            $menu->setName('Default');
            $menu->setMenuType(MenuType::ALaCarte);
            $this->em->flush();
        }

        return $menu;
    }

    protected function section(string $name = 'Grill'): MenuSection
    {
        $section = MenuEntitiesTest::makeSection($this->em, $this->defaultMenu(), $name . bin2hex(random_bytes(2)), 9000);
        $this->em->flush();

        return $section;
    }

    protected function item(?MenuSection $section = null, string $name = 'Gyros', float $price = 6.5): MenuItem
    {
        $item = MenuEntitiesTest::makeItem($this->em, $section ?? $this->section(), $name . bin2hex(random_bytes(2)), $price);
        $item->setInStock(true);
        $this->em->flush();

        return $item;
    }

    /**
     * An OPEN order on $table. `$lines` are `[item, quantity, ['family' => 1, 'held' => false, 'price' => null,
     * 'extras' => [[name, price]], 'discount' => 0.0, 'group' => null]]`; lines share one round unless a `group` is given.
     */
    protected function openOrder(Table $table, array $lines = [], string $at = '2037-05-05 20:00', ?User $waiter = null): Order
    {
        $order = new Order();
        $order->setUuid(Uuid::uuid4()->toString());
        $order->setCreatedAt($this->athens($at));
        $order->setPaidAt(null);
        $order->setStatus('OPEN');
        $order->setAdults(2);
        $order->setMinors(1);
        $order->setNotes('');
        $order->setTable($table);
        $order->setWaiter($waiter);
        $order->setEmployee(null);
        $order->setReservation(null);
        $order->setOrderEntries([]);
        $order->setOrderEntryGroups([]);
        $this->em->persist($order);

        $groups = [];
        $entries = [];
        foreach ($lines as [$item, $quantity, $opts]) {
            $opts ??= [];
            $key = $opts['group'] ?? 'default';
            if (!isset($groups[$key])) {
                $group = new OrderEntryGroup();
                $group->setCreatedAt($this->athens($at)->modify('+' . (count($groups) + 1) . ' minutes'));
                $group->setNotes($opts['groupNote'] ?? '');
                $group->setOrder($order);
                $group->setOrderEntries([]);
                $group->setUser($opts['by'] ?? $waiter);
                $this->em->persist($group);
                $groups[$key] = $group;
            }
            $entry = new OrderEntry();
            $entry->setOrder($order);
            $entry->setMenuItem($item);
            $entry->setMenuItemPrice($opts['price'] ?? $item->getPrice());
            $entry->setQuantity($quantity);
            $entry->setWeight($opts['weight'] ?? null);
            $entry->setDiscount($opts['discount'] ?? 0.0);
            $entry->setDiscountReason($opts['discountReason'] ?? null);
            $entry->setNotes($opts['note'] ?? '');
            $entry->setFamily($opts['family'] ?? 1);
            $entry->setTiming(1);
            $entry->setIsPaid(false);
            $entry->setHeld($opts['held'] ?? false);
            $entry->setOrderEntryGroup($groups[$key]);
            $extras = [];
            foreach ($opts['extras'] ?? [] as [$extraName, $extraPrice]) {
                $extra = new OrderEntryExtra();
                $extra->setName($extraName);
                $extra->setPrice($extraPrice);
                $extra->setOrderEntry($entry);
                $extras[] = $extra;
            }
            $entry->setOrderEntryExtras($extras);
            $entry->setOrderEntryCancellations([]);
            $this->em->persist($entry);
            $entries[] = $entry;
        }
        $order->setOrderEntries($entries);
        $order->setOrderEntryGroups(array_values($groups));
        $this->em->flush();

        return $order;
    }

    protected function booking(string $name, string $when, array $tables, string $status = 'pending', int $adults = 2, int $minors = 1): Reservation
    {
        $r = new Reservation();
        $r->setName($name);
        $r->setAdults($adults);
        $r->setMinors($minors);
        $r->setCreatedAt(new DateTime('2037-01-01 10:00:00'));
        $r->setDateTime(new DateTime($when, HoursSupport::zone()));
        $r->setEmailAddress(null);
        $r->setComments('');
        $r->setIsTableLocked(false);
        $r->setStatus($status);
        $r->setTables($tables);
        $r->setTelephoneNumber('6900000001');
        $r->setDurationMinutes(120);
        $this->em->persist($r);
        $this->em->flush();

        return $r;
    }
}
