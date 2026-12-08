<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Tests\Support\DatabaseTestCase;

/** `PUT /orders-app/api/lines/{id}/family`. */
final class SetFamilyTest extends DatabaseTestCase
{
    use OrdersFixtures;
    use ApiCalls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootApp();
        $this->waiter('Wendy Waiter');
    }

    private function fam(int $lineId, ?array $body): array
    {
        return $this->call('PUT', '/orders-app/api/lines/' . $lineId . '/family', $body);
    }

    private function dues(array $body): array
    {
        $out = [];
        foreach ($body['families'] as $f) {
            $out[$f['n']] = $f['due'];
        }

        return $out;
    }

    public function test_the_money_moves_between_families(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]], [$item, 2, ['family' => 2]]]);
        [$a, $b] = array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());

        [$status, $body] = $this->fam($b, ['family' => 1]);

        $this->assertSame(200, $status);
        $this->assertSame(1500, $this->dues($body)[1]);
        $this->assertSame(0, $this->dues($body)[2] ?? 0);
        $this->assertSame(1, $this->lineIn($body, $b)['family']);

        [, $body] = $this->fam($a, ['family' => 3]);
        $this->assertSame(500, $this->dues($body)[3]);
        $this->assertSame(1000, $this->dues($body)[1]);
    }

    public function test_moving_a_line_into_a_paid_family_unticks_it_and_out_of_one_ticks_the_rest(): void
    {
        $item = $this->item(null, 'Gyros', 5.0);
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 1]], [$item, 1, ['family' => 2]]]);
        [$a, $b] = array_map(fn($e) => $e->getId(), $order->getOrderEntries()->toArray());
        $this->pay($order, 500, 1);
        $this->em->clear();
        $this->fam($a, ['family' => 1]);   // a recompute: A is settled
        $this->assertSame([$a => true, $b => false], $this->ticks($order->getId()));

        $this->fam($b, ['family' => 1]);   // B joins the settled family: A owes again

        $this->assertSame([$a => false, $b => false], $this->ticks($order->getId()));
    }

    public function test_same_family_is_a_no_op_and_bad_values_are_422(): void
    {
        $item = $this->item();
        $order = $this->openOrder($this->table(), [[$item, 1, ['family' => 2]]]);
        $id = $order->getOrderEntries()->first()->getId();

        [$status, $body] = $this->fam($id, ['family' => 2]);
        $this->assertSame(200, $status);
        $this->assertSame(2, $this->lineIn($body, $id)['family']);

        foreach ([['family' => 0], ['family' => 100], ['family' => 'a'], []] as $bad) {
            [$status] = $this->fam($id, $bad);
            $this->assertSame(422, $status);
        }
        [$status] = $this->fam($id, null);
        $this->assertSame(400, $status);
    }

    public function test_unknown_line_404_and_closed_order_409(): void
    {
        $item = $this->item();
        $order = $this->openOrder($this->table(), [[$item, 1, []]]);
        $id = $order->getOrderEntries()->first()->getId();
        [$status] = $this->fam(2000000000, ['family' => 1]);
        $this->assertSame(404, $status);

        $this->reload($order->getId())->setStatus('PAID');
        $this->em->flush();
        [$status, $body] = $this->fam($id, ['family' => 2]);
        $this->assertSame(409, $status);
        $this->assertSame('closed', $body['error']['code']);
    }
}
