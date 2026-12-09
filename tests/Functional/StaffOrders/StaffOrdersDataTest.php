<?php

declare(strict_types=1);

namespace Tests\Functional\StaffOrders;

use Application\Actions\UsersApp\Api\StaffOrdersData;
use Tests\Support\DatabaseTestCase;

final class StaffOrdersDataTest extends DatabaseTestCase
{
    use StaffFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
    }

    private function data(\Domain\Entities\User $user, string $now): array
    {
        $this->em->clear();

        return $this->container->get(StaffOrdersData::class)->payload($this->em->find(\Domain\Entities\User::class, $user->getId()), $this->athens($now));
    }

    public function test_an_employee_with_no_orders_gets_zeroes_and_the_stuff_menu(): void
    {
        $me = $this->waiter('Eve Employee');
        $item = $this->stuffItem();
        $defaultItem = $this->item();

        $p = $this->data($me, '2031-03-10 12:00');

        $this->assertSame(['serverNow', 'user', 'menu', 'printers', 'thisMonth', 'months', 'allTime'], array_keys($p));
        $this->assertSame('Eve Employee', $p['user']['name']);
        $this->assertSame('2031-03-10T12:00:00+02:00', $p['serverNow']);
        $this->assertSame(['key' => '2031-03', 'label' => 'Μάρτιος 2031', 'orders' => 0, 'total' => 0], $p['thisMonth']);
        $this->assertSame([], $p['months']);
        $this->assertSame(['total' => 0, 'since' => null], $p['allTime']);

        $ids = [];
        foreach ($p['menu']['sections'] as $s) {
            foreach ($s['items'] as $i) {
                $ids[] = $i['id'];
            }
        }
        $this->assertContains($item->getId(), $ids);
        $this->assertNotContains($defaultItem->getId(), $ids, 'the Default menu is not the staff menu');
        $printer = $this->printer();
        $parked = $this->printer(false);
        $printers = $this->data($me, '2031-03-10 12:00')['printers'];
        $this->assertContains(['id' => $printer->getId(), 'name' => $printer->getName(), 'isReceiptPrinter' => false], $printers);
        $this->assertNotContains($parked->getId(), array_column($printers, 'id'));
    }

    public function test_only_my_orders_count_and_a_cancelled_one_is_left_out(): void
    {
        $me = $this->waiter('Me Myself');
        $other = $this->waiter('Other One');
        $_SESSION['user'] = $me;
        $a = $this->stuffItem(null, 'Gyros', 3.0);
        $b = $this->stuffItem(null, 'Pita', 1.5);

        $mine = $this->staffOrder($me, '2031-03-05 13:00', [[$a, 2, null], [$b, 1, null]]);
        $this->staffOrder($other, '2031-03-05 14:00', [[$a, 5, null]]);
        $this->staffOrder($me, '2031-03-06 13:00', [[$a, 9, null]], '2031-03-06 13:05');

        $p = $this->data($me, '2031-03-10 12:00');

        $this->assertSame(1, $p['thisMonth']['orders']);
        $this->assertSame(750, $p['thisMonth']['total']);
        $this->assertCount(1, $p['months']);
        $row = $p['months'][0]['list'][0];
        $this->assertSame(['id', 'day', 'time', 'items', 'total'], array_keys($row));
        $this->assertSame([$mine->getId(), 'Τετ 5', '13:00', 750], [$row['id'], $row['day'], $row['time'], $row['total']]);
        $this->assertStringStartsWith('2× Gyros', $p['months'][0]['list'][0]['items']);
        $this->assertStringContainsString(', Pita', $p['months'][0]['list'][0]['items']);
        $this->assertStringNotContainsString('1× ', $p['months'][0]['list'][0]['items']);
        $this->assertSame(['total' => 750, 'since' => '2031-03'], $p['allTime']);
    }

    public function test_the_month_is_the_athens_calendar_month_of_created_at(): void
    {
        $me = $this->waiter('Month Boundary');
        $item = $this->stuffItem(null, 'Coffee', 2.0);
        $late = $this->staffOrder($me, '2031-02-28 23:30', [[$item, 1, null]]);
        $early = $this->staffOrder($me, '2031-03-01 00:30', [[$item, 2, null]]);

        $p = $this->data($me, '2031-03-01 09:00');

        $this->assertSame(['2031-03', '2031-02'], array_column($p['months'], 'key'));
        $this->assertSame('Μάρτιος 2031', $p['months'][0]['label']);
        $this->assertSame('Φεβρουάριος 2031', $p['months'][1]['label']);
        $this->assertSame([$early->getId()], array_column($p['months'][0]['list'], 'id'));
        $this->assertSame('Σάβ 1', $p['months'][0]['list'][0]['day']);
        $this->assertSame('00:30', $p['months'][0]['list'][0]['time']);
        $this->assertSame([$late->getId()], array_column($p['months'][1]['list'], 'id'));
        $this->assertSame('Παρ 28', $p['months'][1]['list'][0]['day']);
        $this->assertSame(400, $p['thisMonth']['total']);
        $this->assertSame(['total' => 600, 'since' => '2031-02'], $p['allTime']);
    }

    public function test_a_month_lists_its_orders_newest_first_and_months_are_newest_first(): void
    {
        $me = $this->waiter('Order Of Things');
        $item = $this->stuffItem();
        $first = $this->staffOrder($me, '2031-04-02 12:00', [[$item, 1, null]]);
        $second = $this->staffOrder($me, '2031-04-09 12:00', [[$item, 1, null]]);
        $old = $this->staffOrder($me, '2031-01-09 12:00', [[$item, 1, null]]);

        $p = $this->data($me, '2031-04-20 12:00');

        $this->assertSame(['2031-04', '2031-01'], array_column($p['months'], 'key'));
        $this->assertSame([$second->getId(), $first->getId()], array_column($p['months'][0]['list'], 'id'));
        $this->assertSame(2, $p['months'][0]['orders']);
        $this->assertSame('2031-01', $p['allTime']['since']);
        $this->assertSame($old->getId(), $p['months'][1]['list'][0]['id']);
    }

    public function test_the_get_route_answers_the_payload_for_the_session_user(): void
    {
        $me = $this->waiter('Route User');
        $item = $this->stuffItem();
        $this->staffOrder($me, '2031-04-02 12:00', [[$item, 1, null]]);

        [$status, $body] = $this->call('GET', '/users-app/api/orders');

        $this->assertSame(200, $status);
        $this->assertSame(['serverNow', 'user', 'menu', 'printers', 'thisMonth', 'months', 'allTime'], array_keys($body));
        $this->assertSame('Route User', $body['user']['name']);
        $this->assertSame('2031-04', $body['allTime']['since']);
    }
}
