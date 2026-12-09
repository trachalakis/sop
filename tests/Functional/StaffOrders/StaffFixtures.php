<?php

declare(strict_types=1);

namespace Tests\Functional\StaffOrders;

use Domain\Entities\Extra;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;
use Domain\Entities\Order;
use Domain\Entities\User;
use Domain\Enums\MenuType;
use Tests\Functional\MenuEntitiesTest;
use Tests\Functional\OrdersApp\ApiCalls;
use Tests\Functional\OrdersApp\OrdersFixtures;

/** Seeding for the staff-orders tests; everything lives in the test's rolled-back transaction. */
trait StaffFixtures
{
    use OrdersFixtures;
    use ApiCalls;

    protected function stuffMenu(): Menu
    {
        $menu = $this->em->getRepository(Menu::class)->findOneBy(['name' => 'Stuff']);
        if ($menu === null) {
            $menu = MenuEntitiesTest::makeMenu($this->em, 'stuff');
            $menu->setName('Stuff');
            $menu->setMenuType(MenuType::ALaCarte);
            $this->em->flush();
        }

        return $menu;
    }

    protected function stuffSection(): MenuSection
    {
        $section = MenuEntitiesTest::makeSection($this->em, $this->stuffMenu(), 'Staff' . bin2hex(random_bytes(2)), 9000);
        $this->em->flush();

        return $section;
    }

    protected function stuffItem(?MenuSection $section = null, string $name = 'Souvlaki', float $price = 2.5): MenuItem
    {
        return $this->item($section ?? $this->stuffSection(), $name, $price);
    }

    /** A closed staff order of $employee, as the legacy action stored it, created at an Athens wall time. */
    protected function staffOrder(User $employee, string $at, array $lines, ?string $cancelledAt = null, string $status = 'CLOSED'): Order
    {
        $order = $this->openOrder($this->table(), $lines, $at);
        $order->setTable(null);
        $order->setEmployee($employee);
        $order->setStatus($status);
        $order->setPaidAt($this->athens($at));
        if ($cancelledAt !== null) {
            $order->cancel($this->athens($cancelledAt));
        }
        $this->em->flush();

        return $order;
    }

    protected function optionGroup(MenuItem $item, string $title, bool $required, int $max, array $extras): array
    {
        $group = new OptionGroup();
        $group->setTitle($title);
        $group->setIsRequired($required);
        $group->setMaxChoices($max);
        $group->setPosition(1);
        $group->setMenuItem($item);
        $item->addOptionGroup($group);
        $this->em->persist($group);
        $out = [];
        foreach ($extras as $i => [$name, $price]) {
            $extra = new Extra($name, $price, $item, null);
            $extra->setPosition($i + 1);
            $extra->setOptionGroup($group);
            $this->em->persist($extra);
            $item->addExtra($extra);
            $out[] = $extra;
        }
        $this->em->flush();

        return $out;
    }

    /** @return array<string, mixed> */
    protected function line(MenuItem $item, array $over = []): array
    {
        return $over + ['itemId' => $item->getId(), 'quantity' => 1, 'note' => '', 'choiceIds' => []];
    }

    protected function post(array $lines, ?string $key = null, string $note = ''): array
    {
        return $this->call('POST', '/users-app/api/orders', ['clientKey' => $key ?? bin2hex(random_bytes(8)), 'note' => $note, 'lines' => $lines]);
    }
}
