<?php

declare(strict_types=1);

namespace Tests\Functional\OrdersApp;

use Application\Actions\OrdersApp\Api\BoardData;
use Application\Actions\OrdersApp\Api\ReservationLink;
use Tests\Support\DatabaseTestCase;

/**
 * Which bookings may be linked to a table being opened. "Now" is 2037-05-05 20:00 Athens (no live booking is that
 * far out), so every booking in the window is one this test seeded.
 */
final class ReservationLinkTest extends DatabaseTestCase
{
    use OrdersFixtures;

    private function link(): ReservationLink
    {
        return $this->container->get(ReservationLink::class);
    }

    /** @return list<int> */
    private function candidateIds(string $tableName): array
    {
        $this->em->clear();

        return array_map(
            static fn($r): int => $r->getId(),
            $this->link()->candidatesFor($tableName, $this->athens('2037-05-05 20:00')),
        );
    }

    public function test_the_window_edges_are_inclusive_at_exactly_sixty_minutes(): void
    {
        $table = $this->table();
        $name = $table->getName();
        $earlyEdge = $this->booking('A', '2037-05-05 19:00', [$name]);
        $lateEdge = $this->booking('B', '2037-05-05 21:00', [$name]);
        $tooEarly = $this->booking('C', '2037-05-05 18:59', [$name]);
        $tooLate = $this->booking('D', '2037-05-05 21:01', [$name]);

        $ids = $this->candidateIds($name);

        $this->assertSame([$earlyEdge->getId(), $lateEdge->getId()], array_values(array_intersect(
            $ids,
            [$earlyEdge->getId(), $lateEdge->getId(), $tooEarly->getId(), $tooLate->getId()],
        )), 'exactly -60 and +60 are in, a minute beyond either is out');
    }

    public function test_named_bookings_come_first_then_table_less_ones_each_by_time(): void
    {
        $table = $this->table();
        $name = $table->getName();
        $looseEarly = $this->booking('L1', '2037-05-05 19:30', []);
        $namedLate = $this->booking('N2', '2037-05-05 20:40', [$name]);
        $namedEarly = $this->booking('N1', '2037-05-05 19:45', [$name, 'other-table']);
        $looseLate = $this->booking('L2', '2037-05-05 20:20', []);

        $this->assertSame(
            [$namedEarly->getId(), $namedLate->getId(), $looseEarly->getId(), $looseLate->getId()],
            $this->candidateIds($name),
        );
    }

    public function test_a_booking_naming_only_other_tables_is_not_a_candidate(): void
    {
        $table = $this->table();
        $other = $this->booking('Elsewhere', '2037-05-05 20:00', ['somewhere-else']);

        $this->assertNotContains($other->getId(), $this->candidateIds($table->getName()));
    }

    public function test_a_booking_held_by_a_live_order_is_not_a_candidate_but_a_cancelled_orders_is(): void
    {
        $table = $this->table();
        $name = $table->getName();
        $held = $this->booking('Held', '2037-05-05 20:00', [$name]);
        $closed = $this->booking('Closed', '2037-05-05 20:05', [$name]);
        $freed = $this->booking('Freed', '2037-05-05 20:10', [$name]);
        $this->waiter();
        $heldBy = $this->openOrder($this->table());
        $heldBy->setReservation($held);
        $closedBy = $this->openOrder($this->table());
        $closedBy->setReservation($closed);
        $closedBy->setStatus('PAID');                      // paid: the party came, the booking is spent
        $cancelledBy = $this->openOrder($this->table());
        $cancelledBy->setReservation($freed);
        $cancelledBy->cancel($this->athens('2037-05-05 20:15'));
        $this->em->flush();

        $ids = $this->candidateIds($name);

        $this->assertNotContains($held->getId(), $ids);
        $this->assertNotContains($closed->getId(), $ids);
        $this->assertContains($freed->getId(), $ids, 'a cancelled order releases its booking');
    }

    public function test_cancelled_and_no_show_bookings_are_not_candidates_arrived_and_pending_are(): void
    {
        $table = $this->table();
        $name = $table->getName();
        $cancelled = $this->booking('Cx', '2037-05-05 20:00', [$name], 'cancelled');
        $noShow = $this->booking('Ns', '2037-05-05 20:00', [$name], 'no_show');
        $arrived = $this->booking('Ar', '2037-05-05 20:00', [$name], 'arrived');
        $pending = $this->booking('Pe', '2037-05-05 20:00', [$name], 'pending');
        $legacy = $this->booking('Lg', '2037-05-05 20:00', [$name], 'CONFIRMED');

        $ids = $this->candidateIds($name);

        $this->assertNotContains($cancelled->getId(), $ids);
        $this->assertNotContains($noShow->getId(), $ids);
        $this->assertContains($arrived->getId(), $ids);
        $this->assertContains($pending->getId(), $ids);
        $this->assertContains($legacy->getId(), $ids, 'a legacy CONFIRMED booking reads pending');
    }

    public function test_is_candidate_agrees_with_candidates_for(): void
    {
        $table = $this->table();
        $in = $this->booking('In', '2037-05-05 20:30', []);
        $out = $this->booking('Out', '2037-05-05 23:00', []);
        $this->em->clear();
        $now = $this->athens('2037-05-05 20:00');
        $link = $this->link();

        $this->assertTrue($link->isCandidate($this->em->find($in::class, $in->getId()), $table->getName(), $now));
        $this->assertFalse($link->isCandidate($this->em->find($out::class, $out->getId()), $table->getName(), $now));
    }

    public function test_the_board_offers_candidates_and_the_next_booking_per_free_table(): void
    {
        $this->waiter();
        $table = $this->table();
        $name = $table->getName();
        $named = $this->booking('Named', '2037-05-05 20:30', [$name], 'pending', 3, 2);
        $loose = $this->booking('Loose', '2037-05-05 19:30', []);
        $later = $this->booking('Later', '2037-05-05 22:30', [$name], 'pending', 4, 1);
        $laterStill = $this->booking('Latest', '2037-05-06 00:30', [$name]);
        $past = $this->booking('Past', '2037-05-05 12:00', [$name]);
        $this->em->clear();

        $board = $this->container->get(BoardData::class)->payload($this->athens('2037-05-05 20:00'));
        $mine = null;
        foreach ($board['freeTables'] as $t) {
            if ($t['id'] === $table->getId()) {
                $mine = $t;
            }
        }

        $this->assertNotNull($mine);
        $this->assertSame(
            [
                ['id' => $named->getId(), 'name' => 'Named', 'time' => '20:30', 'adults' => 3, 'children' => 2, 'hasTable' => true],
                ['id' => $loose->getId(), 'name' => 'Loose', 'time' => '19:30', 'adults' => 2, 'children' => 1, 'hasTable' => false],
            ],
            $mine['candidates'],
        );
        $this->assertSame(['time' => '22:30', 'name' => 'Later', 'people' => 5], $mine['nextBooking'], 'the earliest later booking naming this table that is not a candidate');
        $this->assertNotNull($laterStill);
        $this->assertNotNull($past);
    }

    public function test_next_booking_is_null_when_nothing_later_names_the_table(): void
    {
        $this->waiter();
        $table = $this->table();
        $this->em->clear();

        $board = $this->container->get(BoardData::class)->payload($this->athens('2037-05-05 20:00'));
        foreach ($board['freeTables'] as $t) {
            if ($t['id'] === $table->getId()) {
                $this->assertNull($t['nextBooking']);
                $this->assertSame([], $t['candidates']);

                return;
            }
        }
        $this->fail('the free table is on the board');
    }
}
