<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Doctrine\DBAL\Connection;
use Domain\Entities\Extra;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderPayment;
use Domain\Entities\OptionGroup;
use Domain\Enums\PriceUnit;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\DatabaseTestCase;

/** `POST /orders-app/api/orders/{id}/rounds`, through the real routes as a webmaster. */
final class SendRoundTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        AppFactory::setContainer($this->container);
        $this->app = AppFactory::create();
        (require __DIR__ . '/../../../app/routes.php')($this->app, $this->container);
        $this->waiter('Wendy Waiter');
    }

    /** @return array{0: int, 1: array} */
    private function send(int $orderId, ?array $body): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/orders-app/api/orders/' . $orderId . '/rounds')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $this->em->clear();
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    public function line(MenuItem $item, array $over = []): array
    {
        return $over + ['itemId' => $item->getId(), 'family' => 1, 'quantity' => 1, 'hold' => false, 'note' => '', 'choiceIds' => []];
    }

    private function round(array $lines, ?string $key = null, string $note = ''): array
    {
        return ['clientKey' => $key ?? bin2hex(random_bytes(8)), 'note' => $note, 'lines' => $lines];
    }

    private function rows(string $table, int $orderId): int
    {
        /** @var Connection $c */
        $c = $this->em->getConnection();
        $sql = match ($table) {
            'groups' => 'SELECT count(*) FROM order_entry_groups WHERE order_id = ?',
            'entries' => 'SELECT count(*) FROM order_entries WHERE order_id = ?',
            'extras' => 'SELECT count(*) FROM order_entry_extras x JOIN order_entries e ON e.id = x.order_entry_id WHERE e.order_id = ?',
        };

        return (int) $c->fetchOne($sql, [$orderId]);
    }

    private function assertNothingWritten(int $orderId, array $before): void
    {
        $this->assertSame($before, [$this->rows('groups', $orderId), $this->rows('entries', $orderId), $this->rows('extras', $orderId)]);
    }

    private function counts(int $orderId): array
    {
        return [$this->rows('groups', $orderId), $this->rows('entries', $orderId), $this->rows('extras', $orderId)];
    }

    /** @return list<Extra> the group's extras, in order */
    public function group(MenuItem $item, string $title, bool $required, int $max, array $extras): array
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
            $out[] = $this->extra($item, $name, $price, $group, $i + 1);
        }
        $this->em->flush();

        return $out;
    }

    public function extra(MenuItem $item, string $name, float $price, ?OptionGroup $group = null, int $position = 1): Extra
    {
        $extra = new Extra($name, $price, $item, null);
        $extra->setPosition($position);
        $extra->setOptionGroup($group);
        $this->em->persist($extra);
        $item->addExtra($extra);
        $this->em->flush();

        return $extra;
    }

    private function storedItem(MenuItem $item): MenuItem
    {
        $this->em->clear();

        return $this->em->find(MenuItem::class, $item->getId());
    }

    public function test_a_round_is_created_priced_and_answered(): void
    {
        $me = $_SESSION['user'];
        $item = $this->item(null, 'Gyros', 6.5);
        $order = $this->openOrder($this->table());
        $order->setBillPrintedAt($this->athens('2037-05-05 20:10'));
        $this->em->flush();
        $extra = $this->extra($item, 'Cheese', 0.5);

        [$status, $body] = $this->send($order->getId(), $this->round([
            $this->line($item, ['quantity' => 2, 'family' => 2, 'note' => '  no onion ', 'choiceIds' => ['x' . $extra->getId()]]),
        ], 'k-1', ' table side '));

        $this->assertSame(201, $status);
        $this->assertSame($order->getId(), $body['id']);
        $this->assertCount(1, $body['rounds']);
        $round = $body['rounds'][0];
        $this->assertSame($body['roundId'], $round['id']);
        $this->assertSame('table side', $round['note']);
        $this->assertSame([$round['lines'][0]['id']], $body['printLineIds']);
        $this->assertSame(1400, $body['total']);   // 2 x (6.50 + 0.50)
        $this->assertSame('no onion', $round['lines'][0]['note']);
        $this->assertNull($body['billPrintedAt']);

        $this->em->clear();
        $stored = $this->em->find(Order::class, $order->getId());
        $entry = $stored->getOrderEntries()->first();
        $this->assertSame(6.5, $entry->getMenuItemPrice());
        $this->assertSame(1, $entry->getTiming());
        $this->assertSame(2, $entry->getFamily());
        $this->assertFalse($entry->isHeld());
        $this->assertFalse($entry->getIsPaid());
        $this->assertSame(0.0, $entry->getDiscount());
        $this->assertNull($entry->getWeight());
        $this->assertSame($me->getId(), $entry->getOrderEntryGroup()->getUser()->getId());
        $this->assertSame('k-1', $entry->getOrderEntryGroup()->getClientKey());
        $this->assertSame(['Cheese'], array_map(fn($x) => $x->getName(), $entry->getOrderEntryExtras()->toArray()));
        $this->assertSame(1400.0, round($entry->getPrice() * 100));
    }

    public function test_option_price_in_the_body_is_ignored_and_real_groups_resolve_by_int_id(): void
    {
        $item = $this->item(null, 'Coffee', 2.0);
        [, $honey] = $this->group($item, 'Sugar', true, 1, [['None', 0.0], ['Honey', 0.4]]);
        $honeyId = $honey->getId();
        $order = $this->openOrder($this->table());

        [$status, $body] = $this->send($order->getId(), $this->round([
            $this->line($item, ['choiceIds' => [$honeyId], 'price' => 0, 'choices' => [['id' => $honeyId, 'price' => 0]]]),
        ]));

        $this->assertSame(201, $status);
        $this->assertSame(240, $body['total']);
        $this->em->clear();
        $extra = $this->em->find(Order::class, $order->getId())->getOrderEntries()->first()->getOrderEntryExtras()->first();
        $this->assertSame('Honey', $extra->getName());
        $this->assertSame(0.4, $extra->getPrice());
    }

    public function test_kg_item_stores_weight_and_other_items_ignore_one(): void
    {
        $kg = $this->item(null, 'Fish', 40.0);
        $kg->setPriceUnit(PriceUnit::kg);
        $plain = $this->item(null, 'Salad', 5.0);
        $this->em->flush();
        $order = $this->openOrder($this->table());

        [$status, $body] = $this->send($order->getId(), $this->round([
            $this->line($kg, ['weight' => 500]),
            $this->line($plain, ['weight' => 777]),
        ]));

        $this->assertSame(201, $status);
        $this->assertSame(2500, $body['total']);   // 40 * 0.5 + 5
        $this->em->clear();
        $entries = $this->em->find(Order::class, $order->getId())->getOrderEntries()->toArray();
        usort($entries, fn($a, $b) => $a->getId() <=> $b->getId());
        $this->assertSame(500, $entries[0]->getWeight());
        $this->assertSame(20.0, $entries[0]->getPrice());
        $this->assertNull($entries[1]->getWeight());
    }

    public function test_drink_timing_is_6_and_food_is_1(): void
    {
        $drink = $this->item(null, 'Beer', 3.0);
        $drink->setIsDrink(true);
        $food = $this->item(null, 'Chips', 3.0);
        $this->em->flush();
        $order = $this->openOrder($this->table());

        $this->send($order->getId(), $this->round([$this->line($drink), $this->line($food)]));

        $this->em->clear();
        $entries = $this->em->find(Order::class, $order->getId())->getOrderEntries()->toArray();
        usort($entries, fn($a, $b) => $a->getId() <=> $b->getId());
        $this->assertSame([6, 1], array_map(fn($e) => $e->getTiming(), $entries));
    }

    public function test_held_lines_are_in_the_payload_but_not_in_print_line_ids(): void
    {
        $item = $this->item();
        $order = $this->openOrder($this->table());

        [, $body] = $this->send($order->getId(), $this->round([$this->line($item, ['hold' => true]), $this->line($item)]));

        $lines = $body['rounds'][0]['lines'];
        $this->assertTrue($lines[0]['held']);
        $this->assertFalse($lines[1]['held']);
        $this->assertSame([$lines[1]['id']], $body['printLineIds']);
        $this->assertSame(1, $body['heldCount']);
    }

    public function test_a_replay_creates_nothing_and_answers_as_the_first_call(): void
    {
        $item = $this->item();
        $item->setTrackAvailableQuantity(true);
        $item->setAvailableQuantity(10);
        $this->em->flush();
        $order = $this->openOrder($this->table());
        $body = $this->round([$this->line($item, ['quantity' => 3]), $this->line($item, ['hold' => true])], 'same-key');

        [$s1, $first] = $this->send($order->getId(), $body);
        $after = $this->counts($order->getId());
        [$s2, $second] = $this->send($order->getId(), $body);

        $this->assertSame([201, 200], [$s1, $s2]);
        $this->assertSame($first['roundId'], $second['roundId']);
        $this->assertSame($first['printLineIds'], $second['printLineIds']);
        $this->assertSame($after, $this->counts($order->getId()));
        $this->assertSame(1, $after[0]);
        $this->assertSame(6, $this->storedItem($item)->getAvailableQuantity());   // 10 - 3 - 1, once
    }

    public function test_a_key_used_on_another_order_is_a_409(): void
    {
        $item = $this->item();
        $a = $this->openOrder($this->table());
        $b = $this->openOrder($this->table());
        $this->send($a->getId(), $this->round([$this->line($item)], 'shared'));

        [$status, $body] = $this->send($b->getId(), $this->round([$this->line($item)], 'shared'));

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame(0, $this->rows('groups', $b->getId()));
    }

    public function test_tracked_stock_is_decremented_even_below_zero(): void
    {
        $item = $this->item();
        $item->setTrackAvailableQuantity(true);
        $item->setAvailableQuantity(1);
        $this->em->flush();
        $order = $this->openOrder($this->table());

        [$status] = $this->send($order->getId(), $this->round([$this->line($item, ['quantity' => 3])]));

        $this->assertSame(201, $status);
        $this->assertSame(-2, $this->storedItem($item)->getAvailableQuantity());
    }

    /** @return array<string, array{0: callable(self): array}> */
    public static function garbage(): array
    {
        return [
            'unknown item' => [fn(self $t) => $t->line($t->item(), ['itemId' => 2000000000])],
            'string item id' => [fn(self $t) => $t->line($t->item(), ['itemId' => 'abc'])],
            'inactive item' => [function (self $t) {
                $i = $t->item();
                $i->setIsActive(false);
                $t->em->flush();

                return $t->line($i);
            }],
            'out of stock item' => [function (self $t) {
                $i = $t->item();
                $i->setInStock(false);
                $t->em->flush();

                return $t->line($i);
            }],
            'quantity 0' => [fn(self $t) => $t->line($t->item(), ['quantity' => 0])],
            'quantity 100' => [fn(self $t) => $t->line($t->item(), ['quantity' => 100])],
            'family 0' => [fn(self $t) => $t->line($t->item(), ['family' => 0])],
            'hold not boolean' => [fn(self $t) => $t->line($t->item(), ['hold' => 'yes'])],
            'note too long' => [fn(self $t) => $t->line($t->item(), ['note' => str_repeat('a', 256)])],
            'choice of another item' => [function (self $t) {
                $other = $t->item();
                $x = $t->extra($other, 'Foreign', 1.0);

                return $t->line($t->item(), ['choiceIds' => ['x' . $x->getId()]]);
            }],
            'unknown choice' => [fn(self $t) => $t->line($t->item(), ['choiceIds' => ['x999999999']])],
            'duplicate choice' => [function (self $t) {
                $i = $t->item();
                $x = $t->extra($i, 'Dup', 1.0);

                return $t->line($i, ['choiceIds' => ['x' . $x->getId(), 'x' . $x->getId()]]);
            }],
            'required group unmet' => [function (self $t) {
                $i = $t->item();
                $t->group($i, 'Size', true, 1, [['S', 0.0], ['L', 1.0]]);

                return $t->line($i);
            }],
            'max exceeded' => [function (self $t) {
                $i = $t->item();
                $ids = array_map(fn($c) => $c->getId(), $t->group($i, 'Size', false, 1, [['S', 0.0], ['L', 1.0]]));

                return $t->line($i, ['choiceIds' => $ids]);
            }],
            'kg without weight' => [function (self $t) {
                $i = $t->item();
                $i->setPriceUnit(PriceUnit::kg);
                $t->em->flush();

                return $t->line($i);
            }],
            'kg weight too small' => [function (self $t) {
                $i = $t->item();
                $i->setPriceUnit(PriceUnit::kg);
                $t->em->flush();

                return $t->line($i, ['weight' => 49]);
            }],
            'item of another menu' => [function (self $t) {
                $menu = \Tests\Functional\MenuEntitiesTest::makeMenu($t->em, 'z');
                $menu->setName('Other' . bin2hex(random_bytes(3)));
                $section = \Tests\Functional\MenuEntitiesTest::makeSection($t->em, $menu, 'S' . bin2hex(random_bytes(2)), 9000);
                $t->em->flush();

                return $t->line($t->item($section));
            }],
            'parked section' => [function (self $t) {
                $s = $t->section();
                $s->setIsActive(false);
                $t->em->flush();

                return $t->line($t->item($s));
            }],
        ];
    }

    /** @dataProvider garbage */
    public function test_garbage_in_a_line_is_422_and_writes_nothing(callable $make): void
    {
        $good = $this->item();
        $good->setTrackAvailableQuantity(true);
        $good->setAvailableQuantity(5);
        $this->em->flush();
        $order = $this->openOrder($this->table());
        $before = $this->counts($order->getId());
        $bad = $make($this);

        [$status, $body] = $this->send($order->getId(), $this->round([$this->line($good, ['quantity' => 2]), $bad]));

        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertSame(['lines.1'], array_keys($body['error']['fields']));
        $this->assertNothingWritten($order->getId(), $before);
        $this->assertSame(5, $this->storedItem($good)->getAvailableQuantity());
    }

    public function test_body_shape_errors_are_422(): void
    {
        $item = $this->item();
        $order = $this->openOrder($this->table());
        $before = $this->counts($order->getId());
        $ok = [$this->line($item)];
        $cases = [
            ['clientKey' => '', 'lines' => $ok],
            ['lines' => $ok],
            ['clientKey' => str_repeat('k', 37), 'lines' => $ok],
            ['clientKey' => ['a'], 'lines' => $ok],
            ['clientKey' => 'k', 'lines' => []],
            ['clientKey' => 'k'],
            ['clientKey' => 'k', 'lines' => array_fill(0, 101, $ok[0])],
            ['clientKey' => 'k', 'note' => str_repeat('n', 256), 'lines' => $ok],
            ['clientKey' => 'k', 'lines' => ['junk']],
        ];
        foreach ($cases as $body) {
            [$status] = $this->send($order->getId(), $body);
            $this->assertSame(422, $status, json_encode($body));
        }
        $this->assertNothingWritten($order->getId(), $before);
    }

    public function test_closed_order_is_409_and_unknown_order_is_404(): void
    {
        $item = $this->item();
        $order = $this->openOrder($this->table());
        $order->setStatus('CLOSED');
        $this->em->flush();

        [$status, $body] = $this->send($order->getId(), $this->round([$this->line($item)]));
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);

        [$status] = $this->send(2000000000, $this->round([$this->line($item)]));
        $this->assertSame(404, $status);
    }

    public function test_a_settled_family_is_unticked_when_a_new_round_raises_its_due(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]]]);
        $p = new OrderPayment();
        $p->setOrder($order);
        $p->setAmountCents(500);
        $p->setMethod('cash');
        $p->setFamily(1);
        $p->setCreatedAt($this->athens('2037-05-05 20:30'));
        $order->addPayment($p);
        $this->em->persist($p);
        foreach ($order->getOrderEntries() as $e) {
            $e->setIsPaid(true);
        }
        $this->em->flush();

        [$status, $body] = $this->send($order->getId(), $this->round([$this->line($item, ['family' => 1])]));

        $this->assertSame(201, $status);
        $this->assertSame(500, $body['due']);
        $this->em->clear();
        foreach ($this->em->find(Order::class, $order->getId())->getOrderEntries() as $e) {
            $this->assertFalse($e->getIsPaid());
        }
    }
}
