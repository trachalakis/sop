<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\ShoppingListsApp\Api\ListData;
use Application\Actions\ShoppingListsApp\Api\SaveList;
use Application\Actions\ShoppingListsApp\Api\ShoppingListSupport;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\Printer;
use Domain\Entities\Supplier;
use Domain\Entities\Supply;
use Domain\Entities\SupplyGroup;
use Domain\Enums\PrinterType;
use Domain\Enums\SupplyUnit;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The Shopping Lists app's read and whole-list write (spec 2026-11-04, Builder-check 1-7).
 *
 * The suite runs against the live database, so every fixture is seeded here and every assertion is scoped to the
 * seeded rows (suppliers, supplies, groups) or to a date no real list can have: all instants are in March 2031.
 * Every request runs on an INJECTED Athens clock, never the wall clock.
 *
 * The two "populations" the rules separate are kept apart on purpose: the before-noon and after-noon clocks land
 * on DIFFERENT dates and weekdays (Wed 5th vs Thu 6th), and the delivery fixtures include one supplier whose days
 * contain the active weekday and one whose days exclude it, so neither "always delivers" nor "never delivers"
 * passes.
 */
final class ShoppingListApiTest extends DatabaseTestCase
{
    /** Wed 2031-03-05, Athens (UTC+2 in March, before the end-of-month DST change). */
    private const BEFORE_NOON = '2031-03-05 11:59:00';
    private const AT_NOON = '2031-03-05 12:00:00';
    private const WED = 3;

    private function at(string $when): DateTimeImmutable
    {
        return new DateTimeImmutable($when, HoursSupport::zone());
    }

    private function group(string $name, int $position = 1): SupplyGroup
    {
        return SupplyEntitiesTest::makeGroup($this->em, $name . ' ' . bin2hex(random_bytes(3)), $position);
    }

    /** @param int[]|null $days null leaves the column NULL */
    private function supplier(string $name, ?array $days = null): Supplier
    {
        $supplier = SupplyEntitiesTest::makeSupplier($this->em, $name . ' ' . bin2hex(random_bytes(3)));
        if ($days !== null) {
            $supplier->setDeliveryDays($days);
        }

        return $supplier;
    }

    private function supply(SupplyGroup $group, string $name, float $price, ?Supplier $preferred = null, bool $active = true): Supply
    {
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, $name . ' ' . bin2hex(random_bytes(3)), $price);
        $supply->setSupplier($preferred);
        $supply->setIsActive($active);
        $this->em->flush();

        return $supply;
    }

    private function printer(bool $active, bool $utility): Printer
    {
        $printer = new Printer();
        $printer->setName('shop-' . bin2hex(random_bytes(4)));
        $printer->setIsActive($active);
        $printer->setIsUtilityPrinter($utility);
        $printer->setIsReceiptPrinter(false);
        $printer->setPrinterAddress('10.0.0.9');
        $printer->setPrinterType(PrinterType::SDP);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function payload(string $now): array
    {
        $this->em->clear();

        return $this->container->get(ListData::class)->payload($this->at($now));
    }

    /** @return array{0: int, 1: array} */
    private function save(array $body, string $now = self::BEFORE_NOON): array
    {
        $this->em->clear();
        $at = $this->at($now);
        $action = $this->container->make(SaveList::class, ['clock' => fn(): DateTimeImmutable => $at]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/shopping-lists-app/api/list')->withParsedBody($body);
        $response = $action($request, new Response());

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function listRows(string $date): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT id, notes FROM shopping_lists WHERE date = ?', [$date]);
    }

    /** @return array<int, array{quantity: float, unit_cost: ?float}> by supply id */
    private function entryRows(string $date): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT e.supply_id, e.quantity, e.unit_cost FROM shopping_list_entries e JOIN shopping_lists l ON l.id = e.shopping_list_id WHERE l.date = ?',
            [$date]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['supply_id']] = ['quantity' => (float) $row['quantity'], 'unit_cost' => $row['unit_cost'] === null ? null : (float) $row['unit_cost']];
        }

        return $out;
    }

    /** @return array<string, mixed>|null the group for this supplier id (null = the No-supplier group) */
    private function groupOf(array $payload, ?int $supplierId): ?array
    {
        foreach ($payload['groups'] as $group) {
            if ($group['supplierId'] === $supplierId) {
                return $group;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- active date

    public function test_active_date_is_today_at_11_59_and_tomorrow_at_12_00_athens(): void
    {
        $before = $this->payload(self::BEFORE_NOON);
        $this->assertSame('2031-03-05', $before['activeDate']);
        $this->assertSame('today', $before['relative']);

        $noon = $this->payload(self::AT_NOON);
        $this->assertSame('2031-03-06', $noon['activeDate']);
        $this->assertSame('tomorrow', $noon['relative']);
        $this->assertSame('Πέμπτη 6 Μαρτίου', $noon['dateLabel']);
        $this->assertSame('2031-03-05T12:00:00+02:00', $noon['serverNow']);
    }

    public function test_active_date_is_decided_in_athens_not_in_the_clock_it_is_given(): void
    {
        // 10:00 UTC is 12:00 in Athens (+02:00): tomorrow. Read as UTC wall time it would still be "before noon".
        $utcNoonAthens = new DateTimeImmutable('2031-03-05 10:00:00', new DateTimeZone('UTC'));
        $this->assertSame('2031-03-06', ShoppingListSupport::activeDate($utcNoonAthens)->format('Y-m-d'));
        $utcBefore = new DateTimeImmutable('2031-03-05 09:59:00', new DateTimeZone('UTC'));
        $this->assertSame('2031-03-05', ShoppingListSupport::activeDate($utcBefore)->format('Y-m-d'));
        // 23:30 UTC on the 5th is 01:30 on the 6th in Athens: still before noon there, so the 6th.
        $late = new DateTimeImmutable('2031-03-05 23:30:00', new DateTimeZone('UTC'));
        $this->assertSame('2031-03-06', ShoppingListSupport::activeDate($late)->format('Y-m-d'));
    }

    public function test_afternoon_on_the_last_day_of_a_month_rolls_into_the_next_month(): void
    {
        $this->assertSame('2031-04-01', ShoppingListSupport::activeDate($this->at('2031-03-31 15:00:00'))->format('Y-m-d'));
    }

    // ---------------------------------------------------------------- grouping, delivery, estimate

    public function test_entries_group_by_preferred_supplier_with_a_no_supplier_group_last(): void
    {
        $group = $this->group('Grouping');
        $alpha = $this->supplier('Alpha', [self::WED]);
        $beta = $this->supplier('Beta', [self::WED]);
        $other = $this->supplier('Other-preferred-not-used', [self::WED]);
        $a1 = $this->supply($group, 'A-one', 2.5, $alpha);
        $a2 = $this->supply($group, 'A-two', 1.2, $alpha);
        $b1 = $this->supply($group, 'B-one', 4.0, $beta);
        $loose = $this->supply($group, 'Loose', 4.0, null);
        // A supply that lists $other only as an ALTERNATE is still grouped by its preferred supplier ($beta).
        $b2 = $this->supply($group, 'B-two', 1.0, $beta);
        $b2->setBackupSuppliers(new ArrayCollection([$other]));
        $this->em->flush();

        [$status] = $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [
            ['supplyId' => $a1->getId(), 'quantity' => 3], ['supplyId' => $loose->getId(), 'quantity' => 1],
            ['supplyId' => $b1->getId(), 'quantity' => 1], ['supplyId' => $a2->getId(), 'quantity' => 1], ['supplyId' => $b2->getId(), 'quantity' => 1],
        ]]);
        $this->assertSame(200, $status);

        $payload = $this->payload(self::BEFORE_NOON);
        $ids = array_column($payload['groups'], 'supplierId');
        $this->assertEqualsCanonicalizing([$alpha->getId(), $beta->getId(), null], array_slice($ids, 0, 3));
        $this->assertCount(3, $payload['groups']);
        $this->assertNull($payload['groups'][2]['supplierId'], 'No supplier is last');
        $this->assertSame('Χωρίς προμηθευτή', $payload['groups'][2]['supplierName']);
        $this->assertSame('none', $payload['groups'][2]['delivery']['kind']);
        $this->assertSame([$loose->getId()], array_column($payload['groups'][2]['items'], 'supplyId'));

        $alphaGroup = $this->groupOf($payload, $alpha->getId());
        $this->assertSame(2, $alphaGroup['count']);
        $this->assertSame(
            [$a1->getName(), $a2->getName()],
            array_column($alphaGroup['items'], 'name')
        );
        $betaGroup = $this->groupOf($payload, $beta->getId());
        $this->assertEqualsCanonicalizing([$b1->getId(), $b2->getId()], array_column($betaGroup['items'], 'supplyId'));
        $this->assertNull($this->groupOf($payload, $other->getId()), 'an alternate supplier gets no group');
    }

    public function test_delivery_hint_follows_the_active_weekday(): void
    {
        $group = $this->group('Delivery');
        $null = $this->supplier('NullDays', null);
        $empty = $this->supplier('EmptyDays', []);
        $delivers = $this->supplier('Delivers', [1, self::WED]);
        $closed = $this->supplier('Closed', [1, 5]);
        $entries = [];
        foreach ([$null, $empty, $delivers, $closed] as $supplier) {
            $entries[] = ['supplyId' => $this->supply($group, 'S', 1.0, $supplier)->getId(), 'quantity' => 1];
        }
        $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => $entries]);

        $payload = $this->payload(self::BEFORE_NOON);     // Wednesday
        $this->assertSame('collect', $this->groupOf($payload, $null->getId())['delivery']['kind']);
        $this->assertSame('collect', $this->groupOf($payload, $empty->getId())['delivery']['kind']);
        $this->assertSame('Παραλαβή από εμάς', $this->groupOf($payload, $null->getId())['delivery']['text']);
        $this->assertSame('delivers', $this->groupOf($payload, $delivers->getId())['delivery']['kind']);
        $this->assertSame('Παραδίδει Τετάρτη 05/03', $this->groupOf($payload, $delivers->getId())['delivery']['text']);
        $closedHint = $this->groupOf($payload, $closed->getId())['delivery'];
        $this->assertSame('closed', $closedHint['kind']);
        $this->assertSame('Δεν παραδίδει Τετάρτη · παραδίδει: Δευτέρα, Παρασκευή', $closedHint['text']);
    }

    public function test_delivery_hint_uses_the_active_date_weekday_not_todays(): void
    {
        $group = $this->group('DeliveryDay');
        $thursdayOnly = $this->supplier('ThursdayOnly', [4]);
        $supply = $this->supply($group, 'S', 1.0, $thursdayOnly);
        // The after-noon list is for Thursday the 6th.
        $this->save(['date' => '2031-03-06', 'notes' => '', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 1]]], self::AT_NOON);

        $thursday = $this->payload(self::AT_NOON);
        $this->assertSame('delivers', $this->groupOf($thursday, $thursdayOnly->getId())['delivery']['kind']);

        // Same supplier read on Wednesday's list: same supply is not on that list, so build it there too.
        $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 1]]]);
        $wednesday = $this->payload(self::BEFORE_NOON);
        $this->assertSame('closed', $this->groupOf($wednesday, $thursdayOnly->getId())['delivery']['kind']);
    }

    public function test_estimates_are_last_price_times_quantity_per_line_group_and_total(): void
    {
        $group = $this->group('Estimate');
        $alpha = $this->supplier('Alpha', [self::WED]);
        $beta = $this->supplier('Beta', [self::WED]);
        $a1 = $this->supply($group, 'A-one', 2.50, $alpha);
        $a2 = $this->supply($group, 'A-two', 1.20, $alpha);
        $b1 = $this->supply($group, 'B-one', 0.333, $beta);
        $loose = $this->supply($group, 'Loose', 4.00, null);

        $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [
            ['supplyId' => $a1->getId(), 'quantity' => 3],      // 7.50
            ['supplyId' => $a2->getId(), 'quantity' => 2.5],    // 3.00
            ['supplyId' => $b1->getId(), 'quantity' => 3],      // 0.999 -> 1.00
            ['supplyId' => $loose->getId(), 'quantity' => 1.5], // 6.00
        ]]);

        $payload = $this->payload(self::BEFORE_NOON);
        $alphaGroup = $this->groupOf($payload, $alpha->getId());
        $this->assertEquals(10.50, $alphaGroup['estimate'], 'group = 7.50 + 3.00');
        $this->assertEquals([7.5, 3.0], array_column($alphaGroup['items'], 'lineEstimate'));
        $this->assertEquals(2.5, $alphaGroup['items'][0]['lastPrice']);
        $this->assertEquals(3.0, $alphaGroup['items'][0]['quantity']);
        $this->assertEquals(1.00, $this->groupOf($payload, $beta->getId())['estimate']);
        $this->assertEquals(6.00, $this->groupOf($payload, null)['estimate']);
        // 10.50 + 1.00 + 6.00 = 17.50, and it equals the sum of the groups it shows.
        $this->assertEquals(17.50, $payload['estimateTotal']);
        $this->assertEquals($payload['estimateTotal'], round(array_sum(array_column($payload['groups'], 'estimate')), 2));
    }

    public function test_an_empty_date_reads_as_an_empty_list_and_a_read_creates_nothing(): void
    {
        $payload = $this->payload(self::BEFORE_NOON);
        $this->assertSame([], $payload['list']['entries']);
        $this->assertSame('', $payload['list']['note']);
        $this->assertSame([], $payload['groups']);
        $this->assertEquals(0, $payload['estimateTotal']);
        $this->assertSame([], $this->listRows('2031-03-05'));
    }

    // ---------------------------------------------------------------- catalogue, suppliers, printers

    public function test_catalogue_is_active_supplies_only_grouped_by_category_in_position_order(): void
    {
        $late = $this->group('Late', 9001);
        $early = $this->group('Early', 9000);
        $empty = $this->group('OnlyInactive', 9002);
        $preferred = $this->supplier('Pref', [1]);
        $alt = $this->supplier('Alt', [2]);
        $live = $this->supply($late, 'Live-late', 1.5, $preferred);
        $live->setNote('5 L');
        $live->setPriceUnit(SupplyUnit::crate);
        $live->setBackupSuppliers(new ArrayCollection([$alt]));
        $liveEarly = $this->supply($early, 'Live-early', 2.0, null);
        $dead = $this->supply($late, 'Dead', 1.0, $preferred, false);
        $deadAlone = $this->supply($empty, 'Dead-alone', 1.0, null, false);
        $this->em->flush();

        $payload = $this->payload(self::BEFORE_NOON);
        $catalogue = $payload['catalogue'];

        $groupIds = array_column($catalogue, 'groupId');
        $this->assertNotContains($empty->getId(), $groupIds, 'a category with no active supply is not listed');
        $this->assertLessThan(array_search($late->getId(), $groupIds, true), array_search($early->getId(), $groupIds, true), 'ordered by position');

        $lateRow = $catalogue[array_search($late->getId(), $groupIds, true)];
        $this->assertSame($late->getName(), $lateRow['groupName']);
        $this->assertSame([$live->getId()], array_column($lateRow['supplies'], 'id'), 'the inactive one is not offered');
        $this->assertSame([
            'id' => $live->getId(), 'name' => $live->getName(), 'unit' => 'crate', 'lastPrice' => 1.5,
            'preferredSupplierId' => $preferred->getId(), 'preferredSupplierName' => $preferred->getName(),
            'alternates' => [$alt->getName()], 'note' => '5 L',
        ], $lateRow['supplies'][0]);
        $earlyRow = $catalogue[array_search($early->getId(), $groupIds, true)];
        $this->assertNull($earlyRow['supplies'][0]['preferredSupplierId']);
        $this->assertNull($earlyRow['supplies'][0]['preferredSupplierName']);
        $this->assertSame([], $earlyRow['supplies'][0]['alternates']);

        $all = array_merge(...array_column($catalogue, 'supplies'));
        $this->assertNotContains($dead->getId(), array_column($all, 'id'));
        $this->assertNotContains($deadAlone->getId(), array_column($all, 'id'));
        $this->assertContains($liveEarly->getId(), array_column($all, 'id'));
    }

    public function test_suppliers_carry_contact_delivery_days_and_a_preferred_count(): void
    {
        $group = $this->group('Counts');
        $busy = $this->supplier('Busy', [5, 1]);
        $busy->setContactPerson('Μανώλης');
        $busy->setTelephone('2821000000');
        $busy->setEmail('m@example.test');
        $busy->setNote('Παραγγελία έως 22:00');
        $idle = $this->supplier('Idle', null);
        $this->supply($group, 'One', 1.0, $busy);
        $this->supply($group, 'Two', 1.0, $busy);
        $this->supply($group, 'Gone', 1.0, $busy, false);
        $backupOnly = $this->supply($group, 'Backup', 1.0, null);
        $backupOnly->setBackupSuppliers(new ArrayCollection([$idle]));
        $this->em->flush();

        $rows = [];
        foreach ($this->payload(self::BEFORE_NOON)['suppliers'] as $row) {
            $rows[$row['id']] = $row;
        }
        $this->assertSame([
            'id' => $busy->getId(), 'name' => $busy->getName(), 'contact' => 'Μανώλης', 'phone' => '2821000000', 'email' => 'm@example.test',
            'deliveryDays' => [1, 5], 'note' => 'Παραγγελία έως 22:00', 'preferredCount' => 2,
        ], $rows[$busy->getId()], 'two ACTIVE supplies name it; the inactive one and ordering of days do not change that');
        $this->assertSame(0, $rows[$idle->getId()]['preferredCount'], 'an alternate is not a preferred supplier');
        $this->assertSame([], $rows[$idle->getId()]['deliveryDays']);
    }

    public function test_printers_are_active_utility_printers_only(): void
    {
        $offered = $this->printer(true, true);
        $parked = $this->printer(false, true);
        $till = $this->printer(true, false);

        $payload = $this->payload(self::BEFORE_NOON);
        $ids = array_column($payload['printers'], 'id');
        $this->assertContains($offered->getId(), $ids);
        $this->assertNotContains($parked->getId(), $ids, 'a parked utility printer is not offered');
        $this->assertNotContains($till->getId(), $ids, 'a non-utility printer is never offered');
        $this->assertSame(['id' => $offered->getId(), 'name' => $offered->getName()], $payload['printers'][array_search($offered->getId(), $ids, true)]);

        $expected = array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT id FROM printers WHERE is_active AND is_utility_printer'));
        $this->assertEqualsCanonicalizing($expected, $ids);
    }

    // ---------------------------------------------------------------- the save

    public function test_save_get_or_creates_the_active_list_and_answers_the_refreshed_payload(): void
    {
        $group = $this->group('Save');
        $supplier = $this->supplier('Saver', [self::WED]);
        $milk = $this->supply($group, 'Milk', 1.4, $supplier);
        $this->assertSame([], $this->listRows('2031-03-05'));

        [$status, $body] = $this->save(['date' => '2031-03-05', 'notes' => '  για το πρωί  ', 'entries' => [['supplyId' => $milk->getId(), 'quantity' => 2.5]]]);

        $this->assertSame(200, $status);
        $rows = $this->listRows('2031-03-05');
        $this->assertCount(1, $rows);
        $this->assertSame('για το πρωί', $rows[0]['notes'], 'notes are trimmed');
        $this->assertSame([$milk->getId() => ['quantity' => 2.5, 'unit_cost' => 1.4]], $this->entryRows('2031-03-05'));
        $this->assertSame('2031-03-05', $body['activeDate']);
        $this->assertSame('για το πρωί', $body['list']['note']);
        $this->assertEquals([['supplyId' => $milk->getId(), 'quantity' => 2.5]], $body['list']['entries']);
        $this->assertEquals(3.5, $this->groupOf($body, $supplier->getId())['estimate']);
        $this->assertEquals(3.5, $body['estimateTotal']);
    }

    public function test_save_writes_into_tomorrows_list_after_noon(): void
    {
        $group = $this->group('SaveNoon');
        $supply = $this->supply($group, 'Eggs', 3.0);

        [$status, $body] = $this->save(['date' => '2031-03-06', 'notes' => '', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 1]]], self::AT_NOON);

        $this->assertSame(200, $status);
        $this->assertSame('2031-03-06', $body['activeDate']);
        $this->assertSame([], $this->listRows('2031-03-05'), 'nothing was written to today');
        $this->assertCount(1, $this->listRows('2031-03-06'));
    }

    public function test_second_save_replaces_the_entries_and_the_note_and_does_not_append(): void
    {
        $group = $this->group('Replace');
        $a = $this->supply($group, 'A', 1.0);
        $b = $this->supply($group, 'B', 2.0);
        $c = $this->supply($group, 'C', 3.0);

        $this->save(['date' => '2031-03-05', 'notes' => 'first', 'entries' => [['supplyId' => $a->getId(), 'quantity' => 1], ['supplyId' => $b->getId(), 'quantity' => 2]]]);
        [$status, $body] = $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [['supplyId' => $b->getId(), 'quantity' => 5], ['supplyId' => $c->getId(), 'quantity' => 1]]]);

        $this->assertSame(200, $status);
        $this->assertCount(1, $this->listRows('2031-03-05'), 'still one list for the date');
        $rows = $this->entryRows('2031-03-05');
        $this->assertEqualsCanonicalizing([$b->getId(), $c->getId()], array_keys($rows));
        $this->assertCount(2, $rows);
        $this->assertArrayNotHasKey($a->getId(), $rows, 'the removed line is gone');
        $this->assertSame(5.0, $rows[$b->getId()]['quantity']);
        $this->assertNull($this->listRows('2031-03-05')[0]['notes'], 'an empty note clears the stored one');
        $this->assertSame('', $body['list']['note']);
        $this->assertCount(2, $body['list']['entries']);

        // And an empty save empties the list without deleting it.
        [$status] = $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => []]);
        $this->assertSame(200, $status);
        $this->assertSame([], $this->entryRows('2031-03-05'));
        $this->assertCount(1, $this->listRows('2031-03-05'));
    }

    public function test_save_re_snapshots_unit_cost_from_the_current_price(): void
    {
        $group = $this->group('Snapshot');
        $supply = $this->supply($group, 'Olive oil', 5.0);
        $body = ['date' => '2031-03-05', 'notes' => '', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 2, 'unitCost' => 99]]];

        $this->save($body);
        $this->assertSame(5.0, $this->entryRows('2031-03-05')[$supply->getId()]['unit_cost'], 'the supply price, not the body\'s unitCost');

        $this->em->getConnection()->executeStatement('UPDATE supplies SET price = 7.25 WHERE id = ?', [$supply->getId()]);
        $this->save($body);
        $this->assertSame(7.25, $this->entryRows('2031-03-05')[$supply->getId()]['unit_cost'], 'a later save re-snapshots');
    }

    public function test_save_ignores_unknown_and_inactive_supplies_and_junk_rows(): void
    {
        $group = $this->group('Ignore');
        $live = $this->supply($group, 'Live', 1.0);
        $dead = $this->supply($group, 'Dead', 1.0, null, false);
        $unknownId = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000000 FROM supplies');

        [$status, $body] = $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [
            ['supplyId' => $live->getId(), 'quantity' => 1],
            ['supplyId' => $dead->getId(), 'quantity' => 1],
            ['supplyId' => $unknownId, 'quantity' => 1],
            ['supplyId' => 'abc', 'quantity' => 1],
            ['supplyId' => '3000000000', 'quantity' => 1],
            ['supplyId' => 2147483648, 'quantity' => 1],
            ['supplyId' => '1e30', 'quantity' => 1],
            ['supplyId' => 0, 'quantity' => 1],
            ['supplyId' => -5, 'quantity' => 1],
            ['supplyId' => $live->getId()],
            'junk',
        ]]);

        $this->assertSame(200, $status);
        $this->assertSame([$live->getId()], array_keys($this->entryRows('2031-03-05')));
        $this->assertCount(1, $body['list']['entries']);
    }

    public function test_quantities_zero_negative_and_duplicate_and_fractions(): void
    {
        $group = $this->group('Quantities');
        $zero = $this->supply($group, 'Zero', 1.0);
        $neg = $this->supply($group, 'Neg', 1.0);
        $tiny = $this->supply($group, 'Tiny', 1.0);
        $frac = $this->supply($group, 'Frac', 1.0);
        $dup = $this->supply($group, 'Dup', 1.0);
        $removed = $this->supply($group, 'Removed', 1.0);

        $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [
            ['supplyId' => $zero->getId(), 'quantity' => 0],
            ['supplyId' => $neg->getId(), 'quantity' => -2],
            ['supplyId' => $tiny->getId(), 'quantity' => 0.0001],
            ['supplyId' => $frac->getId(), 'quantity' => '0.75'],
            ['supplyId' => $dup->getId(), 'quantity' => 1],
            ['supplyId' => $dup->getId(), 'quantity' => 4],
            ['supplyId' => $removed->getId(), 'quantity' => 3],
            ['supplyId' => $removed->getId(), 'quantity' => 0],
        ]]);

        $rows = $this->entryRows('2031-03-05');
        $this->assertEqualsCanonicalizing([$frac->getId(), $dup->getId()], array_keys($rows));
        $this->assertSame(0.75, $rows[$frac->getId()]['quantity']);
        $this->assertSame(4.0, $rows[$dup->getId()]['quantity'], 'the same supply twice keeps the last quantity');
    }

    public function test_a_quantity_over_the_cap_is_refused_and_nothing_is_written(): void
    {
        $group = $this->group('Cap');
        $supply = $this->supply($group, 'Cap', 1.0);

        [$status, $body] = $this->save(['date' => '2031-03-05', 'notes' => 'x', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => ShoppingListSupport::MAX_QUANTITY + 1]]]);

        $this->assertSame(422, $status);
        $this->assertSame('validation', $body['error']['code']);
        $this->assertSame([], $this->listRows('2031-03-05'));

        [$status] = $this->save(['date' => '2031-03-05', 'notes' => '', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => ShoppingListSupport::MAX_QUANTITY]]]);
        $this->assertSame(200, $status, 'the cap itself is allowed');
    }

    // ---------------------------------------------------------------- the date guard

    public function test_a_date_other_than_the_active_one_is_a_409_and_writes_nothing(): void
    {
        $group = $this->group('Guard');
        $supply = $this->supply($group, 'Guard', 1.0);
        $this->save(['date' => '2031-03-05', 'notes' => 'keep', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 1]]]);
        $before = [$this->listRows('2031-03-05'), $this->entryRows('2031-03-05')];

        // The client still thinks it is editing the 5th; after noon the active list is the 6th.
        [$status, $body] = $this->save(['date' => '2031-03-05', 'notes' => 'stale', 'entries' => [['supplyId' => $supply->getId(), 'quantity' => 9]]], self::AT_NOON);

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $body['error']['code']);
        $this->assertSame('2031-03-06', $body['error']['fields']['activeDate']);
        $this->assertSame($before, [$this->listRows('2031-03-05'), $this->entryRows('2031-03-05')], 'the old list is untouched');
        $this->assertSame([], $this->listRows('2031-03-06'), 'and no new list was created');
    }

    public function test_a_missing_or_garbled_date_is_a_409_too(): void
    {
        foreach ([[], ['date' => ''], ['date' => 'tomorrow'], ['date' => 20310305], ['date' => '2031-03-05 ']] as $extra) {
            [$status] = $this->save($extra + ['notes' => '', 'entries' => []]);
            $this->assertSame(409, $status, json_encode($extra));
        }
        $this->assertSame([], $this->listRows('2031-03-05'));
    }
}
