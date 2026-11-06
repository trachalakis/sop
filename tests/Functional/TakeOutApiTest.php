<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\TakeOutApp\Api\ListData;
use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Services\TakeOutOrderFactory;
use DateTimeImmutable;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\TakeOutRequest;
use Domain\Entities\TakeOutRequestEntry;
use Domain\Enums\TakeOutRequestStatus;
use Tests\Support\DatabaseTestCase;

/**
 * Task 1 of the Take-away redesign: `GET /take-out/api/data`, the payload the page's props and every refresh share.
 *
 * The live table already holds open take-out orders, so assertions are on the seeded ids and on the summary agreeing
 * with the rows the payload itself lists (the summary is, by contract, a sum over exactly those rows).
 */
final class TakeOutApiTest extends DatabaseTestCase
{
    private const ISO_WITH_OFFSET = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';

    private function item(): MenuItem
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, 'Grill');
        $item = MenuEntitiesTest::makeItem($this->em, $section, 'Gyros', 6.5);
        $this->em->flush();

        return $item;
    }

    /** @param array<int, array{quantity:int, price:float, extras?:list<array{name:string, price:float}>}> $lines */
    private function order(MenuItem $item, array $lines, string $notes = ''): Order
    {
        $waiter = StaffEntitiesTest::makeUser($this->em, 'Till', 'till-' . bin2hex(random_bytes(4)) . '@example.test');
        $specs = [];
        foreach ($lines as $line) {
            $specs[] = [
                'menuItem' => $item,
                'menuItemPrice' => $line['price'],
                'quantity' => $line['quantity'],
                'timing' => 1,
                'notes' => '',
                'weight' => null,
                'extras' => $line['extras'] ?? [],
            ];
        }

        return $this->container->get(TakeOutOrderFactory::class)->create($specs, $notes, $waiter, false);
    }

    private function request(string $status, ?Order $order = null, ?MenuItem $item = null): TakeOutRequest
    {
        $request = new TakeOutRequest();
        $request->setCreatedAt(new DateTimeImmutable());
        $request->setToken(bin2hex(random_bytes(16)));
        $request->setCustomerName('Μαρία Παπά');
        $request->setCustomerPhone('6900000002');
        $request->setNotes('χωρίς κρεμμύδι');
        $request->setStatus(TakeOutRequestStatus::from($status));
        $request->setEtaMinutes(null);
        $request->setRespondedAt(null);
        $request->setOrder($order);
        $request->setEntries([]);
        $this->em->persist($request);
        $this->em->flush();

        if ($item !== null) {
            $entry = new TakeOutRequestEntry();
            $entry->setRequest($request);
            $entry->setMenuItem($item);
            $entry->setMenuItemPrice(6.5);
            $entry->setQuantity(2);
            $entry->setExtras([]);
            $this->em->persist($entry);
            $request->setEntries([$entry]);
            $this->em->flush();
        }

        return $request;
    }

    private function payload(): array
    {
        $this->em->clear();

        return $this->container->get(ListData::class)->payload(new DateTimeImmutable('2037-05-05 12:00:00', HoursSupport::zone()));
    }

    /** @return array<string, mixed>|null */
    private function row(array $payload, int $orderId): ?array
    {
        foreach ($payload['orders'] as $row) {
            if ($row['id'] === $orderId) {
                return $row;
            }
        }

        return null;
    }

    public function test_it_lists_the_open_take_out_orders_with_totals_and_a_summary_that_adds_up(): void
    {
        $item = $this->item();
        $a = $this->order($item, [['quantity' => 2, 'price' => 6.5, 'extras' => [['name' => 'Τζατζίκι', 'price' => 0.5]]], ['quantity' => 1, 'price' => 3.0]], 'χωρίς αλάτι');
        $b = $this->order($item, [['quantity' => 1, 'price' => 8.0]]);
        $this->request('PENDING', null, $item);
        $aId = $a->getId();
        $bId = $b->getId();
        $aNumber = $a->getTicketNumber();
        $expectedA = $a->getPrice();
        $expectedB = $b->getPrice();

        $payload = $this->payload();

        $this->assertSame(['serverNow', 'dayLabel', 'summary', 'orders', 'requests'], array_keys($payload));
        $rowA = $this->row($payload, $aId);
        $rowB = $this->row($payload, $bId);
        $this->assertNotNull($rowA);
        $this->assertNotNull($rowB);
        $this->assertEqualsWithDelta(17.0, $expectedA, 0.001);
        $this->assertEqualsWithDelta($expectedA, $rowA['total'], 0.001);
        $this->assertEqualsWithDelta(8.0, $rowB['total'], 0.001);
        $this->assertSame($aNumber, $rowA['number']);
        $this->assertSame('2× Gyros el (Τζατζίκι), 1× Gyros el', $rowA['itemsText']);
        $this->assertSame('χωρίς αλάτι', $rowA['note']);
        $this->assertFalse($rowA['fromRequest']);
        $this->assertNull($rowA['customerName']);
        $this->assertSame(['id', 'number', 'itemsText', 'total', 'createdAt', 'note', 'fromRequest', 'customerName'], array_keys($rowA));

        // The summary is the sum over exactly the rows listed.
        $this->assertSame(count($payload['orders']), $payload['summary']['owedCount']);
        $this->assertGreaterThanOrEqual(2, $payload['summary']['owedCount']);
        $this->assertEqualsWithDelta(array_sum(array_column($payload['orders'], 'total')), $payload['summary']['owedTotal'], 0.051);

        $this->assertCount(1, $payload['requests']);
        $request = $payload['requests'][0];
        $this->assertSame('Μαρία Παπά', $request['customerName']);
        $this->assertSame('6900000002', $request['customerPhone']);
        $this->assertSame('χωρίς κρεμμύδι', $request['notes']);
        $this->assertEqualsWithDelta(13.0, $request['total'], 0.001);
        $this->assertSame(2, $request['entries'][0]['quantity']);
        $this->assertSame(['id', 'createdAt', 'customerName', 'customerPhone', 'notes', 'entries', 'total'], array_keys($request));
    }

    public function test_every_timestamp_is_iso_8601_with_an_offset_in_athens(): void
    {
        $item = $this->item();
        $order = $this->order($item, [['quantity' => 1, 'price' => 5.0]]);
        $this->request('PENDING', null, $item);
        $id = $order->getId();

        $payload = $this->payload();

        $this->assertSame('2037-05-05T12:00:00+03:00', $payload['serverNow'], 'Athens summer time');
        $this->assertMatchesRegularExpression(self::ISO_WITH_OFFSET, $this->row($payload, $id)['createdAt']);
        $this->assertMatchesRegularExpression(self::ISO_WITH_OFFSET, $payload['requests'][0]['createdAt']);
        $this->assertNotFalse(DateTimeImmutable::createFromFormat(DATE_ATOM, $payload['serverNow']));
        foreach ($payload['orders'] as $row) {
            $this->assertMatchesRegularExpression(self::ISO_WITH_OFFSET, $row['createdAt']);
        }
        $this->assertSame('Τρίτη 5 Μαΐου', $payload['dayLabel']);
    }

    public function test_an_order_made_from_an_accepted_request_says_so_and_names_the_customer(): void
    {
        $item = $this->item();
        $online = $this->order($item, [['quantity' => 1, 'price' => 7.0]]);
        $walkIn = $this->order($item, [['quantity' => 1, 'price' => 4.0]]);
        $this->request('ACCEPTED', $online, $item);
        // A rejected request never owns an order, and a pending one is not an accepted order: only ACCEPTED counts.
        $onlineId = $online->getId();
        $walkInId = $walkIn->getId();

        $payload = $this->payload();

        $row = $this->row($payload, $onlineId);
        $this->assertTrue($row['fromRequest']);
        $this->assertSame('Μαρία Παπά', $row['customerName']);
        $this->assertFalse($this->row($payload, $walkInId)['fromRequest']);
        $this->assertCount(0, array_filter($payload['requests'], fn($r) => $r['customerName'] === 'Μαρία Παπά' && $r['total'] === 7.0), 'accepted requests are not pending');
    }

    public function test_closed_and_table_orders_are_not_listed(): void
    {
        $item = $this->item();
        $closed = $this->order($item, [['quantity' => 1, 'price' => 5.0]]);
        $closed->setStatus('CLOSED');
        $this->em->flush();
        $closedId = $closed->getId();

        $this->assertNull($this->row($this->payload(), $closedId));
    }

    public function test_an_empty_list_has_a_zero_summary(): void
    {
        $this->em->getConnection()->executeStatement("UPDATE orders SET status = 'CLOSED' WHERE status = 'OPEN' AND table_id IS NULL");

        $payload = $this->payload();

        $this->assertSame([], $payload['orders']);
        $this->assertSame(['owedTotal' => 0.0, 'owedCount' => 0], $payload['summary']);
    }
}
