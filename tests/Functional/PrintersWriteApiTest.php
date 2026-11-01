<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\CreatePrinter;
use Application\Actions\Admin\Api\Printers\DeletePrinter;
use Application\Actions\Admin\Api\Printers\PrinterInput;
use Application\Actions\Admin\Api\Printers\UpdatePrinter;
use Application\GraphQl\Types\AdminQueryType;
use Doctrine\Common\Collections\ArrayCollection;
use Domain\Entities\MenuSection;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Services\ApcuCache;
use DateTimeImmutable;
use DateTimeZone;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\ApiTestCase;

/**
 * The printers write path: `POST /admin/api/printers`, `PUT|DELETE /admin/api/printers/{id}` (spec
 * 2026-10-30-printers-page-design 1.4, 1.6).
 *
 * **Both destructive paths have no database-level protection, and that is what this file is about.**
 * `print_jobs.printer` holds the printer's NAME with no foreign key, and `menu_items_printers` has no foreign key
 * on either column (`menu_sections_printers` does, and cascades). So nothing but the code under test stops a
 * rename stranding a queue under a name no printer answers to, or a delete leaving routing rows pointing at an id
 * that is gone. Every claim here is therefore read back off the tables themselves -- counted rows, raw columns --
 * never off the response the action chose to send.
 *
 * Every printer, job, menu and section a test reads it seeds itself, printers under `label-<hex>` names no real
 * printer has: the install's four `printers`, 37 `print_jobs` and 859 `menu_items_printers` rows are the owner's
 * live data, and the transaction DatabaseTestCase opens around every test is rolled back.
 *
 * Timestamps are written through entities, never through raw SQL `now()`: DBAL formats a `timestamptz` with
 * `Y-m-d H:i:sO` on the way in, so the value stored has no microseconds and hydrates back. A raw `now() -
 * interval` would store six fractional digits that `createFromFormat` then refuses.
 */
final class PrintersWriteApiTest extends ApiTestCase
{
    // ---------------------------------------------------------------- fixtures

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    /** A name no live printer has, short enough to leave room for a suffix a test appends. */
    private function label(): string
    {
        return 'label-' . bin2hex(random_bytes(4));
    }

    /**
     * A printer of this install's shape.
     *
     * `isReceiptPrinter` goes through `setIsReceiptPrinter()`, which is the setter this task added in place of
     * `setHasReceiptPrinter()` -- the one that assigned a dynamic property and left the typed one uninitialised,
     * so that Doctrine sent NULL into `is_receipt_printer NOT NULL` and `/admin/printers/create` 500ed.
     */
    private function printer(
        ?string $name = null,
        bool $active = true,
        bool $receipt = false,
        bool $utility = false,
        PrinterType $type = PrinterType::SDP,
        string $address = '10.0.0.1',
    ): Printer {
        $printer = new Printer();
        $printer->setName($name ?? $this->label());
        $printer->setIsActive($active);
        $printer->setPrinterAddress($address);
        $printer->setPrinterType($type);
        $printer->setIsUtilityPrinter($utility);
        $printer->setIsReceiptPrinter($receipt);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    /**
     * A job queued under a printer NAME, which is all `print_jobs` records: the column is free text with no
     * foreign key, so a job can name a printer that does not exist and a test can seed one that does.
     */
    private function job(string $printer, PrintJobStatus $status = PrintJobStatus::pending, string $createdAt = '-1 hour'): PrintJob
    {
        $job = new PrintJob();
        $job->setPrinter($printer);
        $job->setXml('<epos-print>' . bin2hex(random_bytes(3)) . '</epos-print>');
        $job->setCreatedAt($this->now($createdAt));
        if ($status === PrintJobStatus::failed) {
            $job->markFailed($this->now($createdAt));
        } else {
            $job->setStatus($status);
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /**
     * A section of its own menu with `$items` items, each routed to every one of `$printers`, and the mirror set to
     * the same.
     *
     * `$items` is here because `menu_items_printers` holds one row per ITEM: with one item per section a row count
     * and a category count are the same number, and the live table is 859 rows across 65 categories.
     */
    private function section(string $name, array $printers, int $items = 1): MenuSection
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name, 1);
        for ($i = 1; $i <= $items; $i++) {
            $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item ' . $i, 5.0, $i);
            $item->setPrinters(new ArrayCollection($printers));
        }
        $section->setPrinters(new ArrayCollection($printers));
        $this->em->flush();

        return $section;
    }

    // ---------------------------------------------------------------- the endpoints

    private function create(array $body): array
    {
        $response = $this->call(CreatePrinter::class, 'POST', '/admin/api/printers', $body);

        return [$response->getStatusCode(), $this->json($response)];
    }

    private function update(Printer $printer, array $body): array
    {
        $id = (string) $printer->getId();
        $response = $this->call(UpdatePrinter::class, 'PUT', '/admin/api/printers/' . $id, $body, ['id' => $id]);

        return [$response->getStatusCode(), $this->json($response)];
    }

    /**
     * The id is read BEFORE the call and returned with the answer: Doctrine resets a removed entity's identifier
     * on flush, so `$printer->getId()` throws on an uninitialised property once the delete has gone through, and
     * every assertion here is a raw read keyed on that id.
     *
     * @return array{0: int, 1: array, 2: int} status, body, and the id the printer had
     */
    private function delete(Printer $printer): array
    {
        $id = $printer->getId();
        $response = $this->call(DeletePrinter::class, 'DELETE', '/admin/api/printers/' . $id, null, ['id' => (string) $id]);

        return [$response->getStatusCode(), $this->json($response), $id];
    }

    /** A valid create body, so each test can change the one key it is about. */
    private function body(array $overrides = []): array
    {
        return array_replace([
            'name' => $this->label(),
            'isActive' => true,
            'printerType' => 'server_direct_print',
            'printerAddress' => '10.0.0.7',
        ], $overrides);
    }

    // ---------------------------------------------------------------- raw reads

    /** The printer row as the database holds it, including the two legacy booleans. */
    private function rowOf(int $id): array|false
    {
        return $this->em->getConnection()->fetchAssociative(
            'SELECT name, is_receipt_printer, is_utility_printer, is_active, printer_type, printer_address
               FROM printers WHERE id = ?',
            [$id]
        );
    }

    private function jobsNamed(string $printer): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM print_jobs WHERE printer = ?',
            [$printer]
        );
    }

    private function routeRows(int $printerId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM menu_items_printers WHERE station_id = ?',
            [$printerId]
        );
    }

    private function mirrorRows(int $printerId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM menu_sections_printers WHERE printer_id = ?',
            [$printerId]
        );
    }

    private function allRouteRows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM menu_items_printers');
    }

    private function printersNamed(string $name): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM printers WHERE name = ?', [$name]);
    }

    // ---------------------------------------------------------------- create

    /**
     * The repair of spec 1.6. `Printer::setHasReceiptPrinter()` assigned `$this->hasReceiptPrinter` -- a DYNAMIC
     * property -- so the typed `isReceiptPrinter` stayed uninitialised and Doctrine sent NULL into
     * `is_receipt_printer NOT NULL`: every `/admin/printers/create` was a 500. The method is gone, and the row
     * this endpoint writes carries a real `false` rather than nothing.
     */
    public function test_a_printer_can_be_created_without_the_dynamic_property_crash(): void
    {
        $body = $this->body();

        [$status, $payload] = $this->create($body);

        $this->assertSame(201, $status, 'the create answers 201, not a 500 from an uninitialised property');
        $this->assertArrayHasKey('printerId', $payload, 'the drawer is told which printer it just made');
        $row = $this->rowOf($payload['printerId']);
        $this->assertSame($body['name'], $row['name']);
        $this->assertFalse($row['is_receipt_printer'], 'a real false reached the NOT NULL column');
        $this->assertFalse($row['is_utility_printer'], 'and the flag the shopping-lists app reads is written false, never NULL');
        $this->assertTrue($row['is_active']);
        $this->assertSame('10.0.0.7', $row['printer_address'], 'the address asked for, never 0.0.0.0');

        $this->assertFalse(
            method_exists(Printer::class, 'setHasReceiptPrinter'),
            'the setter that assigned a dynamic property is gone'
        );
        $printer = $this->em->getRepository(Printer::class)->find($payload['printerId']);
        $this->assertFalse(
            property_exists($printer, 'hasReceiptPrinter'),
            'and nothing created the dynamic property it used to write'
        );
    }

    /** A create with nothing but a name and a type: active, neither flag set, and an address only if the type needs one. */
    public function test_a_create_fills_in_the_defaults_the_page_does_not_send(): void
    {
        $name = $this->label();

        [$status, $payload] = $this->create(['name' => $name, 'printerType' => 'cloud_prnt']);

        $this->assertSame(201, $status, json_encode($payload));
        $row = $this->rowOf($payload['printerId']);
        $this->assertTrue($row['is_active'], 'a printer is added to be used');
        $this->assertFalse($row['is_receipt_printer']);
        $this->assertFalse($row['is_utility_printer']);
        $this->assertSame('cloud_prnt', $row['printer_type']);
    }

    /**
     * Decision 4. The unique index behind `printers.name` exists only because the liveness migration added it --
     * the entity had claimed `unique: true` with no index behind it -- and a 23505 reaching the browser is a 500
     * on a form the owner can fix in a second.
     *
     * `isOpen()` is what separates the guard from the index: a failed flush CLOSES the EntityManager, so a 409
     * that came from the index leaves the unit of work dead. This one refuses the name before the insert.
     */
    public function test_a_duplicate_name_is_409_not_a_500(): void
    {
        $taken = $this->printer();

        [$status, $payload] = $this->create($this->body(['name' => $taken->getName()]));

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $payload['error']['code']);
        $this->assertArrayHasKey('name', $payload['error']['fields'], 'the drawer can mark the field');
        $this->assertSame(1, $this->printersNamed($taken->getName()), 'nothing was inserted');
        $this->assertTrue($this->em->isOpen(), 'the name was refused before the insert, not by the unique index');

        // The same on a rename, where the collision is with a printer that is not the one being saved.
        $other = $this->printer();
        $was = $other->getName();
        [$status, $payload] = $this->update($other, ['name' => $taken->getName()]);
        $this->assertSame(409, $status);
        $this->assertSame('conflict', $payload['error']['code']);
        $this->assertSame($was, $this->rowOf($other->getId())['name'], 'the rename did not happen');
        $this->assertTrue($this->em->isOpen());

        // And saving a printer under its OWN name is not a collision: the guard excludes the row being saved.
        [$status] = $this->update($other, ['name' => $was, 'isActive' => false]);
        $this->assertSame(200, $status, 'its own name is not taken by someone else');
    }

    /**
     * Decision 3. `PrinterName::isAddressable()` is the one-copy rule both device endpoints already use, and the
     * reason it is a rule and not a cast is the NUL byte: libpq reads a NUL as the end of the string, so a bound
     * `"Bar\0junk"` reaches the database as `"Bar"` and matches the printer called `Bar`.
     *
     * The assertion that no row was written is what makes this a test of `isAddressable()` and not of emptiness:
     * without the rule the NUL name is a string of the right length, so it would pass every other check and be
     * INSERTED under a silently truncated name.
     */
    public function test_a_name_failing_is_addressable_is_422(): void
    {
        $base = $this->label();
        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM printers');

        $cases = [
            'nul' => $base . "\0junk",
            // Not UTF-8: a lone continuation byte, which the database would refuse out of the query itself.
            'bad encoding' => "label-\xC3\x28",
            'empty' => '',
            'blank' => '   ',
            'not a string' => ['label-x'],
        ];
        foreach ($cases as $label => $name) {
            [$status, $payload] = $this->create($this->body(['name' => $name]));
            $this->assertSame(422, $status, $label);
            $this->assertSame('validation', $payload['error']['code'], $label);
            $this->assertArrayHasKey('name', $payload['error']['fields'], $label);
        }

        $this->assertSame(0, $this->printersNamed($base), 'the NUL name was not inserted truncated either');
        $this->assertSame(
            $before,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM printers'),
            'no row was written by any of them'
        );
        $this->assertTrue($this->em->isOpen(), 'nothing reached the database to close the unit of work');
    }

    /**
     * `printers.name` is `varchar(64)` and `print_jobs.printer` is too, so a longer name is a 22001 from the
     * driver rather than a form error. Both sides of the boundary are asserted: a rule written `>=` would refuse
     * the 64 the column holds.
     */
    public function test_a_name_longer_than_64_is_422(): void
    {
        $exactly64 = str_pad('label-' . bin2hex(random_bytes(4)), PrinterInput::MAX_NAME, 'a');
        $this->assertSame(64, PrinterInput::MAX_NAME);
        $this->assertSame(64, strlen($exactly64));

        [$status, $payload] = $this->create($this->body(['name' => $exactly64 . 'b']));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('name', $payload['error']['fields']);
        $this->assertSame(0, $this->printersNamed($exactly64 . 'b'));

        [$status, $payload] = $this->create($this->body(['name' => $exactly64]));
        $this->assertSame(201, $status, 'the longest name the column holds is allowed');
        $this->assertSame($exactly64, $this->rowOf($payload['printerId'])['name']);
    }

    /**
     * The limit is 64 CHARACTERS, as PostgreSQL counts a `varchar(64)` — not 64 bytes. Greek is the interface
     * language of this install, so a rule written in bytes would refuse every name over about 32 letters while its
     * message said 64, and the owner could not tell why.
     *
     * The fixture's own byte length is asserted, so the claim is read off it rather than assumed: this name is 64
     * characters and more than 64 bytes, which is the only shape that can tell the two rules apart.
     */
    public function test_a_greek_name_is_measured_in_characters_not_bytes(): void
    {
        $prefix = 'Εκτυπωτής-' . bin2hex(random_bytes(4));
        $longest = $prefix . str_repeat('ά', PrinterInput::MAX_NAME - mb_strlen($prefix));
        $this->assertSame(64, mb_strlen($longest));
        $this->assertGreaterThan(64, strlen($longest), 'and more than 64 bytes, which is what makes this a test');

        [$status, $payload] = $this->create($this->body(['name' => $longest]));
        $this->assertSame(201, $status, json_encode($payload));
        $this->assertSame($longest, $this->rowOf($payload['printerId'])['name']);

        [$status, $payload] = $this->create($this->body(['name' => $longest . 'ή']));
        $this->assertSame(422, $status, 'one character past the column');
        $this->assertSame(PrinterInput::NAME_TOO_LONG, $payload['error']['fields']['name']);
    }

    /**
     * `printer_address` is `varchar(64) NOT NULL` as well, so a longer address is a 22001 from the driver — a 500
     * on a form the owner could have fixed in a second, which is the exact failure class the name rule exists to
     * prevent. Both sides of the boundary, and the non-string case, which is reported rather than silently blanked:
     * blanking it would answer 200 while leaving an SDP printer with nowhere for the server to push to.
     */
    public function test_an_address_longer_than_64_is_422_and_a_non_string_one_too(): void
    {
        $this->assertSame(64, PrinterInput::MAX_ADDRESS);
        $longest = str_pad('10.0.0.', PrinterInput::MAX_ADDRESS, 'x');
        $this->assertSame(64, strlen($longest));

        [$status, $payload] = $this->create($this->body(['printerAddress' => $longest]));
        $this->assertSame(201, $status, json_encode($payload));
        $this->assertSame($longest, $this->rowOf($payload['printerId'])['printer_address']);

        $before = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM printers');
        [$status, $payload] = $this->create($this->body(['printerAddress' => $longest . 'x']));
        $this->assertSame(422, $status);
        $this->assertSame(PrinterInput::ADDRESS_TOO_LONG, $payload['error']['fields']['printerAddress']);

        // A non-string on a CloudPRNT printer, where a blanked address is otherwise ACCEPTED: nothing else in this
        // file can tell "reported" from "silently blanked".
        [$status, $payload] = $this->create($this->body(['printerType' => 'cloud_prnt', 'printerAddress' => 123]));
        $this->assertSame(422, $status);
        $this->assertSame(PrinterInput::ADDRESS_INVALID, $payload['error']['fields']['printerAddress']);

        $this->assertSame(
            $before,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM printers'),
            'neither of them wrote a row'
        );
        // And a stored address at the limit is not re-validated into a refusal when something else is saved.
        $printer = $this->printer(address: $longest);
        [$status, $payload] = $this->update($printer, ['isActive' => false]);
        $this->assertSame(200, $status, json_encode($payload));
    }

    /**
     * Review Focus 1 and 2, and decision 5. `printer_address` is NOT NULL while the entity types it `?string`, and
     * the legacy `CreatePrinter` hard-coded `'0.0.0.0'` -- an address that looks like an address and is not one,
     * which is part of why that action is being replaced. A CloudPRNT printer dials the server, so it has no
     * address to give; an SDP printer is the one the server pushes to, so a blank one cannot print at all.
     */
    public function test_a_blank_address_is_accepted_for_cloud_prnt_and_refused_for_sdp(): void
    {
        [$status, $payload] = $this->create($this->body(['printerType' => 'cloud_prnt', 'printerAddress' => '']));
        $this->assertSame(201, $status, json_encode($payload));
        $this->assertSame('', $this->rowOf($payload['printerId'])['printer_address'], 'blank stays blank: never 0.0.0.0');

        $body = $this->body(['printerType' => 'cloud_prnt']);
        unset($body['printerAddress']);
        [$status, $payload] = $this->create($body);
        $this->assertSame(201, $status, json_encode($payload));
        $this->assertSame('', $this->rowOf($payload['printerId'])['printer_address'], 'an absent address is blank, not a default');

        foreach (['', '   ', null] as $blank) {
            [$status, $payload] = $this->create($this->body(['printerType' => 'server_direct_print', 'printerAddress' => $blank]));
            $this->assertSame(422, $status, var_export($blank, true));
            $this->assertArrayHasKey('printerAddress', $payload['error']['fields'], var_export($blank, true));
        }
        $body = $this->body();
        unset($body['printerAddress']);
        [$status, $payload] = $this->create($body);
        $this->assertSame(422, $status, 'an SDP printer with no address at all');
        $this->assertArrayHasKey('printerAddress', $payload['error']['fields']);

        // On a save the rule is read from the type and address the save would LEAVE BEHIND, not from the keys the
        // body happens to carry. All three combinations are here, because each one is a different mistake:

        // the type changes and the address is not sent, and there is none stored -> refused
        $cloud = $this->printer(type: PrinterType::CloudPRNT, address: '');
        [$status, $payload] = $this->update($cloud, ['printerType' => 'server_direct_print']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('printerAddress', $payload['error']['fields']);
        $this->assertSame('cloud_prnt', $this->rowOf($cloud->getId())['printer_type'], 'the type did not change');

        // the ADDRESS is blanked and the type is not sent, and the stored type is SDP -> refused, because this is
        // how an SDP printer is silently made unable to print: the server has nowhere to push to.
        $sdp = $this->printer(type: PrinterType::SDP, address: '10.0.0.4');
        [$status, $payload] = $this->update($sdp, ['printerAddress' => '']);
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('printerAddress', $payload['error']['fields']);
        $this->assertSame('10.0.0.4', $this->rowOf($sdp->getId())['printer_address'], 'the address is still there');

        // the type changes to SDP and the address is not sent, but one IS stored -> allowed, since the printer
        // ends up with an address. A rule read from the body alone would refuse this correct save.
        $addressed = $this->printer(type: PrinterType::CloudPRNT, address: '10.0.0.5');
        [$status, $payload] = $this->update($addressed, ['printerType' => 'server_direct_print']);
        $this->assertSame(200, $status, json_encode($payload));
        $row = $this->rowOf($addressed->getId());
        $this->assertSame('server_direct_print', $row['printer_type']);
        $this->assertSame('10.0.0.5', $row['printer_address'], 'the stored address is what satisfied the rule');
    }

    // ---------------------------------------------------------------- the receipt flag, the utility flag, and no role

    /**
     * `printers.role` is gone (spec 2026-11-01-routing-moves-to-menu-admin-design 1.1): it was a label, and `bill` was
     * `is_receipt_printer` spelled twice. The flag stays, as a plain boolean the create body carries.
     *
     * The three printers are the three shapes of the one boolean -- asked for, asked against, and not asked -- so a
     * create that wrote the wrong value, or ignored the key, fails one of them.
     */
    public function test_a_printer_is_created_with_the_receipt_flag_and_no_role(): void
    {
        [$status, $payload] = $this->create($this->body(['isReceiptPrinter' => true]));
        $this->assertSame(201, $status, json_encode($payload));
        $on = $this->rowOf($payload['printerId']);
        $this->assertTrue($on['is_receipt_printer'], 'asked for, written');
        $this->assertFalse($on['is_utility_printer'], 'and nothing else was written');

        [, $payload] = $this->create($this->body(['isReceiptPrinter' => false, 'isUtilityPrinter' => true]));
        $off = $this->rowOf($payload['printerId']);
        $this->assertFalse($off['is_receipt_printer'], 'asked against, written');
        $this->assertTrue($off['is_utility_printer']);

        [, $payload] = $this->create($this->body());
        $this->assertFalse($this->rowOf($payload['printerId'])['is_receipt_printer'], 'not asked: a new printer collects no bills');

        // The published row says the same, under the key the drawer reads.
        $row = array_values(array_filter(
            $payload['printers'],
            fn(array $p): bool => $p['id'] === $payload['printerId']
        ))[0];
        $this->assertFalse($row['isReceiptPrinter']);

        // No role anywhere: not mapped, not accessible.
        $metadata = $this->em->getClassMetadata(Printer::class);
        $this->assertFalse($metadata->hasField('role'), 'the entity no longer maps the column');
        $this->assertFalse(method_exists(Printer::class, 'getRole'));
        $this->assertFalse(method_exists(Printer::class, 'setRole'));
    }

    /**
     * `PUT {isReceiptPrinter: true}` and nothing else: the one key that was sent is the one that moves, and neither
     * the utility flag (which the shopping-lists app reads) nor anything else is written beside it. The fixture is a
     * UTILITY printer, because a non-utility one cannot tell "never writes the flag" from "writes false".
     */
    public function test_the_receipt_flag_is_editable_on_its_own(): void
    {
        $printer = $this->printer(utility: true, receipt: false);

        [$status, $payload] = $this->update($printer, ['isReceiptPrinter' => true]);

        $this->assertSame(200, $status, json_encode($payload));
        $row = $this->rowOf($printer->getId());
        $this->assertTrue($row['is_receipt_printer']);
        $this->assertTrue($row['is_utility_printer'], 'the shopping list still has its printer');
        $this->assertTrue($row['is_active']);
        $this->assertSame('10.0.0.1', $row['printer_address']);

        // And off again. A flag that could only be set would be half a control.
        [$status] = $this->update($printer, ['isReceiptPrinter' => false]);
        $this->assertSame(200, $status);
        $row = $this->rowOf($printer->getId());
        $this->assertFalse($row['is_receipt_printer']);
        $this->assertTrue($row['is_utility_printer']);

        // **A PUT that says nothing about it leaves a receipt printer alone.** This is the partial-body shape the
        // endpoint exists for -- the live `Receipts` printer parked with `{isActive: false}` -- and a default applied
        // here would clear `is_receipt_printer`, which the orders app reads to find the printer a bill goes to.
        // Every other PUT in this file is on a printer where "leave it alone" and "reset to false" write the same
        // row and prove nothing.
        $receipts = $this->printer(receipt: true);
        [$status, $payload] = $this->update($receipts, ['isActive' => false]);
        $this->assertSame(200, $status, json_encode($payload));
        $row = $this->rowOf($receipts->getId());
        $this->assertTrue($row['is_receipt_printer'], 'a save about something else did not clear it');
        $this->assertFalse($row['is_active'], 'while the key that was sent did take');
    }

    /**
     * **`is_utility_printer` is editable, and only by its own control.**
     *
     * `update_printer.twig:59-63` was its only editor and this sub-project deleted that form, so between then and
     * now `Printer::setIsUtilityPrinter()` had no production caller at all: the shopping list's printer -- live,
     * that is `Pass` -- was frozen in the database, and replacing the device would have needed SQL.
     *
     * Both fixtures carry the OTHER flag in the opposite state to the one being edited, so a write of either flag
     * that leaked into the other is caught in both directions.
     */
    public function test_the_utility_flag_is_editable_on_its_own(): void
    {
        $printer = $this->printer(utility: false, receipt: true);

        [$status, $payload] = $this->update($printer, ['isUtilityPrinter' => true]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $row = $this->rowOf($printer->getId());
        $this->assertTrue($row['is_utility_printer'], 'the shopping list can be pointed at a printer');
        $this->assertTrue($row['is_receipt_printer'], 'and the receipt flag was not written beside it');

        // And off again. A flag that could only be set would be half a control.
        [$status] = $this->update($printer, ['isUtilityPrinter' => false]);
        $this->assertSame(200, $status);
        $row = $this->rowOf($printer->getId());
        $this->assertFalse($row['is_utility_printer']);
        $this->assertTrue($row['is_receipt_printer']);

        // A create can ask for it too, because the drawer sends every field on a create as well -- a toggle the
        // owner set that the save silently dropped would be a control that lies.
        [$status, $payload] = $this->create($this->body(['isUtilityPrinter' => true]));
        $this->assertSame(201, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $row = $this->rowOf($payload['printerId']);
        $this->assertTrue($row['is_utility_printer']);
        $this->assertFalse($row['is_receipt_printer']);

        // Still off when nothing asks: a new printer is not the shopping list's printer by accident.
        [, $plain] = $this->create($this->body());
        $this->assertFalse($this->rowOf($plain['printerId'])['is_utility_printer']);
    }

    /**
     * Both flags in one body, in all four combinations: each is written from its own key and neither reads the
     * other, so there is no invariant between them -- one boolean needs none.
     */
    public function test_the_two_flags_are_independent_in_every_combination(): void
    {
        $printer = $this->printer();

        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$receipt, $utility]) {
            [$status, $payload] = $this->update($printer, ['isReceiptPrinter' => $receipt, 'isUtilityPrinter' => $utility]);
            $this->assertSame(200, $status, json_encode($payload));
            $row = $this->rowOf($printer->getId());
            $this->assertSame($receipt, $row['is_receipt_printer'], 'receipt ' . json_encode([$receipt, $utility]));
            $this->assertSame($utility, $row['is_utility_printer'], 'utility ' . json_encode([$receipt, $utility]));
        }
    }

    /**
     * **`is_receipt_printer` still drives the composer.** `receipt-canvas.js` branches on `printer.isReceiptPrinter`
     * at `:106`, `:119` and `:165` -- which entries print, whether prices print, whether a total prints -- and it
     * reads that flag from the GraphQL `printers` query every waiter app runs, not from this page's payload. So the
     * toggle is only worth anything if what the drawer writes is what that query then answers.
     *
     * Written through the endpoint and read back through the schema, on two printers whose flags are opposite, so a
     * toggle that wrote the wrong boolean, or a GraphQL field that stopped following the entity, fails. And the
     * `Printer` type has no `role` field to read.
     */
    public function test_the_receipt_toggle_is_what_the_composers_graphql_query_reads(): void
    {
        $toggled = $this->printer(receipt: false, utility: true);
        $untouched = $this->printer(receipt: true, utility: false);
        $this->update($toggled, ['isReceiptPrinter' => true]);
        $this->update($untouched, ['isActive' => true]);

        $schema = new Schema(['query' => new AdminQueryType()]);
        $result = GraphQL::executeQuery(
            $schema,
            '{ printers { name isReceiptPrinter isUtilityPrinter } }',
            null,
            $this->container
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $byName = array_column($result['data']['printers'], null, 'name');
        $this->assertTrue($byName[$toggled->getName()]['isReceiptPrinter'], 'the toggle is what the composer reads');
        $this->assertTrue($byName[$toggled->getName()]['isUtilityPrinter'], 'and the shopping-lists flag beside it was not touched');
        $this->assertTrue($byName[$untouched->getName()]['isReceiptPrinter'], 'a save about something else left it');
        $this->assertFalse($byName[$untouched->getName()]['isUtilityPrinter']);

        $this->update($toggled, ['isReceiptPrinter' => false]);
        $again = GraphQL::executeQuery($schema, '{ printers { name isReceiptPrinter } }', null, $this->container)->toArray();
        $this->assertFalse(array_column($again['data']['printers'], null, 'name')[$toggled->getName()]['isReceiptPrinter']);

        $printerType = $schema->getType('Printer');
        $this->assertTrue($printerType->hasField('isReceiptPrinter'));
        $this->assertFalse($printerType->hasField('role'), 'the composer has no role to read, and never did');
    }

    /**
     * The exact key list of a published printer, on the write path's own response: there is no `role`, and a body that
     * still carries one -- a browser tab opened before this deploy -- is neither an error nor written anywhere.
     */
    public function test_no_payload_field_is_named_role(): void
    {
        $printer = $this->printer(receipt: true);

        [$status, $payload] = $this->update($printer, ['isActive' => false, 'role' => 'bar']);

        $this->assertSame(200, $status, 'a stale body carrying role is ignored, not refused');
        $row = array_values(array_filter(
            $payload['printers'],
            fn(array $p): bool => $p['id'] === $printer->getId()
        ))[0];
        $this->assertSame([
            'id', 'name', 'health', 'lastSeenAt', 'lastStatus', 'lastError',
            'isActive', 'isReceiptPrinter', 'isUtilityPrinter', 'printerType', 'printerAddress', 'routeNames', 'routeCount', 'queued',
        ], array_keys($row));
        $this->assertTrue($row['isReceiptPrinter'], 'the stale role did not clear the flag it used to imply');
        $this->assertFalse($row['isActive'], 'while the key that was meant did take');
    }

    public function test_an_unknown_type_or_a_non_boolean_flag_is_422(): void
    {
        [$status, $payload] = $this->create($this->body(['printerType' => 'bluetooth']));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('printerType', $payload['error']['fields']);

        [$status, $payload] = $this->create($this->body(['isActive' => 'yes']));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('isActive', $payload['error']['fields']);

        // The same rule for the receipt flag and the utility flag: a real boolean, never `'0'` or `'yes'`. The legacy form read every
        // non-empty string as true, which is how `'false'` used to switch a thing on.
        [$status, $payload] = $this->create($this->body(['isReceiptPrinter' => 'yes']));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('isReceiptPrinter', $payload['error']['fields']);

        [$status, $payload] = $this->create($this->body(['isUtilityPrinter' => 'yes']));
        $this->assertSame(422, $status);
        $this->assertArrayHasKey('isUtilityPrinter', $payload['error']['fields']);
    }

    public function test_a_body_that_is_not_an_object_is_400(): void
    {
        $response = $this->call(CreatePrinter::class, 'POST', '/admin/api/printers', null);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('bad_request', $this->json($response)['error']['code']);
    }

    public function test_an_unknown_id_is_404_on_update_and_delete(): void
    {
        foreach (['999999999', '0', 'abc', ''] as $junk) {
            $update = $this->call(UpdatePrinter::class, 'PUT', '/admin/api/printers/' . $junk, ['isActive' => false], ['id' => $junk]);
            $this->assertSame(404, $update->getStatusCode(), 'update ' . var_export($junk, true));
            $this->assertSame('not_found', $this->json($update)['error']['code']);

            $delete = $this->call(DeletePrinter::class, 'DELETE', '/admin/api/printers/' . $junk, null, ['id' => $junk]);
            $this->assertSame(404, $delete->getStatusCode(), 'delete ' . var_export($junk, true));
            $this->assertSame('not_found', $this->json($delete)['error']['code']);
        }
    }

    // ---------------------------------------------------------------- rename

    /**
     * `print_jobs.printer` holds the NAME with no foreign key, so a rename that moved only the printer row would
     * leave its queue addressed to a printer that no longer exists -- invisible to every screen, and never printed
     * again. The move is part of the rename, in one transaction, and the response says how many so the drawer can
     * report it instead of the owner finding out from the kitchen.
     */
    public function test_a_rename_moves_the_printers_queued_jobs(): void
    {
        $printer = $this->printer();
        $old = $printer->getName();
        $new = $this->label();
        $pending = [$this->job($old)->getId(), $this->job($old)->getId()];
        $failed = $this->job($old, PrintJobStatus::failed, '-3 days')->getId();

        [$status, $payload] = $this->update($printer, ['name' => $new]);

        $this->assertSame(200, $status);
        $this->assertSame(3, $payload['movedJobs'], 'the drawer is told how many jobs moved');
        $this->assertSame($new, $this->rowOf($printer->getId())['name']);
        $this->assertSame(0, $this->jobsNamed($old), 'nothing is left addressed to a name no printer answers to');
        $this->assertSame(3, $this->jobsNamed($new));
        foreach (array_merge($pending, [$failed]) as $id) {
            $this->assertSame(
                $new,
                $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$id]),
                'job ' . $id
            );
        }
        // Whatever its status: a failed job is the one the owner is about to retry, and a pending one is about to
        // print. Moving only one kind would strand the other.
        $this->assertSame(
            ['failed' => 1, 'pending' => 2],
            $this->statusesNamed($new)
        );
    }

    /** @return array<string,int> how many jobs of each status carry this printer name, status-keyed and sorted */
    private function statusesNamed(string $printer): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT status, COUNT(*) AS n FROM print_jobs WHERE printer = ? GROUP BY status',
            [$printer]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[$row['status']] = (int) $row['n'];
        }
        ksort($out);

        return $out;
    }

    /**
     * The queue is keyed by name alone, so two printers whose jobs are identical in every other respect are told
     * apart by nothing but that name. A fixture whose second printer had differently staged jobs could not tell a
     * correct move from one that swept the table.
     */
    public function test_a_rename_leaves_another_printers_identically_staged_jobs_alone(): void
    {
        $renamed = $this->printer();
        $other = $this->printer();
        $old = $renamed->getName();
        $untouched = $other->getName();
        $this->job($old);
        $this->job($old, PrintJobStatus::failed, '-3 days');
        $mine = [$this->job($untouched)->getId(), $this->job($untouched, PrintJobStatus::failed, '-3 days')->getId()];
        $new = $this->label();

        [$status, $payload] = $this->update($renamed, ['name' => $new]);

        $this->assertSame(200, $status);
        $this->assertSame(2, $payload['movedJobs']);
        $this->assertSame(2, $this->jobsNamed($untouched), 'the other printer still has both of its jobs');
        $this->assertSame($untouched, $this->rowOf($other->getId())['name']);
        foreach ($mine as $id) {
            $this->assertSame(
                $untouched,
                $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$id]),
                'job ' . $id . ' belongs to the printer that was not renamed'
            );
        }
    }

    /**
     * Review Focus 4, which is the concurrency guard made testable: the UPDATE matches the old name EXACTLY, so no
     * prefix, trailing space or NUL-truncated variant can sweep another printer's jobs into the rename.
     *
     * The NUL case is read back off the fixture rather than asserted from intent. libpq reads a NUL as the end of
     * the string, so a job seeded as `<base>\0junk` is STORED as `<base>` -- it is a job of this printer, and it
     * moves. That is exactly why `isAddressable()` refuses a NUL on the way in: a rename TO such a name would
     * silently address the whole queue to a truncated name, and a rename FROM one would match a printer nobody
     * asked about.
     */
    public function test_a_rename_matches_the_old_name_exactly(): void
    {
        $base = $this->label();
        $printer = $this->printer($base);
        $mine = $this->job($base)->getId();
        $prefixed = $this->job($base . '2')->getId();
        $spaced = $this->job($base . ' ')->getId();
        // `printers_name_unique` is case-sensitive, so `Bar` and `bar` are two real printers that could both be on
        // this floor; a match written ILIKE would sweep one into the other's rename.
        $upper = $this->job(strtoupper($base))->getId();
        $withNul = $this->job($base . "\0junk")->getId();
        $new = $this->label();

        // Read off the fixture: what the database actually holds for the NUL row decides what the rename must do
        // with it. If libpq ever stopped truncating, this assertion is what would say so.
        $this->assertSame(
            $base,
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$withNul]),
            'libpq truncated the NUL name on the way in, so this row IS one of this printer\'s jobs'
        );

        [$status, $payload] = $this->update($printer, ['name' => $new]);

        $this->assertSame(200, $status);
        $this->assertSame(2, $payload['movedJobs'], 'the two rows that genuinely carry the old name');
        $this->assertSame(2, $this->jobsNamed($new));
        $this->assertSame(
            [$base . '2', $base . ' '],
            [
                $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$prefixed]),
                $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$spaced]),
            ],
            'a longer name and a trailing space are different printers, not variants of this one'
        );
        $this->assertSame(1, $this->jobsNamed($base . '2'));
        $this->assertSame(1, $this->jobsNamed($base . ' '));
        $this->assertSame(
            strtoupper($base),
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$upper]),
            'and the same name in capitals is a different printer'
        );
        $this->assertSame(1, $this->jobsNamed(strtoupper($base)));
        $this->assertSame(
            $new,
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$mine])
        );
    }

    /**
     * **A wildcard in a printer's name is a literal, and that is the dimension the exact-match rule is really
     * about.**
     *
     * `renamePrinter()`'s docblock calls its exactness load-bearing -- *"written as a prefix or a LIKE it would
     * sweep a neighbour's queue onto this printer's new name, which no screen would ever show"* -- and the whole
     * 1320-test suite passed with `WHERE printer = :old` changed to `WHERE printer LIKE :old`. It is not an
     * equivalent mutation: `PrinterName::isAddressable()` refuses only a NUL, a non-UTF-8 string, an empty one and
     * a non-string, so `_` and `%` are ordinary characters in a printer's name. Every other rename fixture in this
     * file uses `label-x`, `label-x2` and a trailing space -- all wildcard-free, over which `=` and `LIKE` are
     * literally the same function. That is the coinciding population, and this is the fixture that breaks it.
     *
     * `_` matches any single character and `%` any run of them, so each of the two printers below has a neighbour
     * its own name would match as a pattern, and `movedJobs` would report the inflated number as if it were right.
     */
    public function test_a_wildcard_in_a_name_is_matched_as_a_literal(): void
    {
        $base = $this->label();
        $underscore = $this->printer($base . '_2');
        $percent = $this->printer($base . '%');
        // The neighbours. Real printers on this floor, not only queue rows: both names are addressable.
        $this->printer($base . '12');
        $this->printer($base . 'XYZ');

        $mine = $this->job($base . '_2')->getId();
        $neighbour = $this->job($base . '12')->getId();
        $alsoMine = $this->job($base . '%')->getId();
        $farNeighbour = $this->job($base . 'XYZ')->getId();

        // Read off the database rather than from intent: the OLD NAME, used as a LIKE pattern, matches two jobs --
        // its own and the neighbour's. That is what makes the mutant inflate the count rather than merely differ
        // from it, and it is the whole premise of this test.
        //
        // The pattern has to be the old name for this to say anything. `LIKE '<neighbour literal>'` carries no
        // wildcard at all, so it is `=` in disguise and would only have established "one job carries that name".
        $this->assertSame(
            2,
            (int) $this->em->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM print_jobs WHERE printer LIKE ?',
                [$base . '_2']
            ),
            'premise: the old name IS a pattern, and it matches the neighbour as well as its own job'
        );

        $renamedUnderscore = $this->label();
        [$status, $payload] = $this->update($underscore, ['name' => $renamedUnderscore]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $payload['movedJobs'], 'only the row whose name IS the old name, never the one `_` matches');
        $this->assertSame(1, $this->jobsNamed($renamedUnderscore));
        $this->assertSame(
            $base . '12',
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$neighbour]),
            'the neighbour `label-…_2` matches as a LIKE pattern kept its own queue'
        );
        $this->assertSame(
            $renamedUnderscore,
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$mine])
        );

        // `%` is the broader half of the same hole: as a pattern it matches every name that starts with $base,
        // which here is four of them.
        $renamedPercent = $this->label();
        [$status, $payload] = $this->update($percent, ['name' => $renamedPercent]);

        $this->assertSame(200, $status, json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $payload['movedJobs'], 'and `%` is a character in a name, not "everything after $base"');
        $this->assertSame(1, $this->jobsNamed($renamedPercent));
        $this->assertSame(
            $base . 'XYZ',
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$farNeighbour])
        );
        $this->assertSame(
            $renamedPercent,
            $this->em->getConnection()->fetchOne('SELECT printer FROM print_jobs WHERE id = ?', [$alsoMine])
        );
        // And the first rename's own row was not swept by the second's `%` either.
        $this->assertSame(1, $this->jobsNamed($renamedUnderscore));
    }

    /** A save that does not touch the name runs no UPDATE over the queue and says so. */
    public function test_an_update_that_does_not_rename_moves_nothing(): void
    {
        $printer = $this->printer();
        $name = $printer->getName();
        $this->job($name);

        [$status, $payload] = $this->update($printer, ['isActive' => false, 'isReceiptPrinter' => true]);

        $this->assertSame(200, $status);
        $this->assertSame(0, $payload['movedJobs']);
        $this->assertSame(1, $this->jobsNamed($name));
    }

    /** The rename is reported by the list the response carries, so the drawer cannot show a stale name. */
    public function test_the_write_responses_carry_the_refreshed_list(): void
    {
        $printer = $this->printer();
        $new = $this->label();

        [, $payload] = $this->update($printer, ['name' => $new]);

        $names = array_column($payload['printers'], 'name');
        $this->assertContains($new, $names);
        $this->assertArrayHasKey('endpointKeyed', $payload, 'the same payload the page opens with');
    }

    // ---------------------------------------------------------------- delete

    /**
     * Spec 1.4. Deleting `Receipts` today would strand 24 rows naming a printer that no longer exists, invisible
     * to every screen: there is no foreign key to refuse it and no page that lists a job whose printer is gone.
     * So the delete is refused while anything is queued, and the owner clears or deactivates first.
     *
     * The fixture separates "has jobs" from "has pending or failed jobs": a printer whose only job is COMPLETED is
     * deleted, because a completed job is a receipt of something that already printed, not work that would be lost.
     */
    public function test_a_delete_is_refused_while_jobs_exist(): void
    {
        $printer = $this->printer();
        $name = $printer->getName();
        $this->job($name);
        $this->job($name, PrintJobStatus::failed, '-3 days');
        $this->job($name, PrintJobStatus::failed, '-5 days');
        $this->section('Ψητά ' . bin2hex(random_bytes(2)), [$printer]);
        $routes = $this->routeRows($printer->getId());
        $this->assertGreaterThan(0, $routes, 'the fixture routes a category here');

        [$status, $payload] = $this->delete($printer);

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $payload['error']['code']);
        $this->assertSame(['pending' => '1', 'failed' => '2'], $payload['error']['fields'], 'how many, so the page can say');
        $this->assertStringContainsString('2', $payload['error']['message']);
        $this->assertStringContainsString('1', $payload['error']['message']);
        // And only the remedy that works. The sentence used to offer "or deactivate the printer", which does not
        // lift this guard -- it is on the pending/failed counts -- so an owner who followed the second half got the
        // identical 409. Deactivating is an alternative to deleting, not a way through it.
        $this->assertStringNotContainsStringIgnoringCase(
            'απενεργοποιήσ',
            $payload['error']['message'],
            'the refusal offers no remedy that leaves the refusal in place'
        );
        [$deactivated] = $this->update($printer, ['isActive' => false]);
        $this->assertSame(200, $deactivated);
        [$stillRefused] = $this->delete($printer);
        $this->assertSame(409, $stillRefused, 'read back off the endpoint: deactivating really does not lift it');
        $this->assertNotFalse($this->rowOf($printer->getId()), 'the printer is still there');
        $this->assertSame(3, $this->jobsNamed($name), 'and so is its queue');
        $this->assertSame($routes, $this->routeRows($printer->getId()), 'a refused delete clears no routing either');

        // Completed jobs are not work in progress, so they do not hold the printer.
        $done = $this->printer();
        $this->job($done->getName(), PrintJobStatus::completed, '-3 days');
        [$status, $payload, $doneId] = $this->delete($done);
        $this->assertSame(200, $status, json_encode($payload));
        $this->assertFalse($this->rowOf($doneId));
    }

    /**
     * **Either side of the guard refuses on its own**, and the failed-only case is the one this install is in: 0
     * pending and 37 failed on all four printers. A fixture with both kinds at once cannot tell `pending OR failed`
     * from `pending AND failed` -- and under `AND` every live printer deletes cleanly and all 37 rows strand under
     * a name nothing answers to, which is the one outcome spec 1.4 exists to prevent.
     */
    public function test_a_delete_is_refused_for_pending_alone_and_for_failed_alone(): void
    {
        // The live shape: nothing pending, failures only.
        $failedOnly = $this->printer();
        $this->job($failedOnly->getName(), PrintJobStatus::failed, '-5 days');
        $this->job($failedOnly->getName(), PrintJobStatus::failed, '-150 days');
        [$status, $payload, $id] = $this->delete($failedOnly);
        $this->assertSame(409, $status, 'failures alone hold the printer');
        $this->assertSame(['pending' => '0', 'failed' => '2'], $payload['error']['fields']);
        $this->assertNotFalse($this->rowOf($id));
        $this->assertSame(2, $this->jobsNamed($failedOnly->getName()));

        // The other side: queued work and no failures at all.
        $pendingOnly = $this->printer();
        $this->job($pendingOnly->getName(), PrintJobStatus::pending, '-1 hour');
        [$status, $payload, $id] = $this->delete($pendingOnly);
        $this->assertSame(409, $status, 'pending work alone holds it too');
        $this->assertSame(['pending' => '1', 'failed' => '0'], $payload['error']['fields']);
        $this->assertNotFalse($this->rowOf($id));
        $this->assertSame(1, $this->jobsNamed($pendingOnly->getName()));

        // And with neither, it goes: the guard is about these two statuses and not about having a history.
        $empty = $this->printer();
        [$status, $payload, $id] = $this->delete($empty);
        $this->assertSame(200, $status, json_encode($payload));
        $this->assertFalse($this->rowOf($id));
    }

    /**
     * `menu_items_printers` has NO foreign key on either column, so nothing but this delete stops a routing row
     * pointing at an id that is gone -- a row nothing else would ever remove, and `getEffectivePrinters()` would
     * hand the composer a printer that cannot be loaded.
     *
     * Counted off the TABLE, not off the printer's absence: the whole risk is rows that survive the row they point
     * at. The second printer's rows are counted too, because a cleanup written without its WHERE clause empties
     * the table for everyone -- 859 live rows.
     */
    public function test_a_delete_clears_menu_items_printers(): void
    {
        $printer = $this->printer();
        $other = $this->printer();
        $this->section('Ψητά ' . bin2hex(random_bytes(2)), [$printer, $other]);
        $this->section('Σαλάτες ' . bin2hex(random_bytes(2)), [$printer]);
        $this->section('Ποτά ' . bin2hex(random_bytes(2)), [$other]);
        $mine = $this->routeRows($printer->getId());
        $theirs = $this->routeRows($other->getId());
        $total = $this->allRouteRows();
        $this->assertSame(2, $mine);
        $this->assertSame(2, $theirs);
        $this->assertSame(2, $this->mirrorRows($printer->getId()));

        [$status, $payload, $id] = $this->delete($printer);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(0, $this->routeRows($id), 'no routing row survives the printer it names');
        $this->assertSame($theirs, $this->routeRows($other->getId()), 'and the other printer keeps every one of its routes');
        $this->assertSame($total - $mine, $this->allRouteRows(), 'exactly this printer\'s rows went');
        $this->assertSame(2, $payload['clearedRoutes'], 'the response reports what it cleared');
        // The mirror has foreign keys of its own and cascades; this asserts that claim rather than assuming it.
        $this->assertSame(0, $this->mirrorRows($id));
        $this->assertFalse($this->rowOf($id));
    }

    /**
     * What the removal dialog is allowed to say. The design file's *"Categories routed here will fall back to X"*
     * rests on a fallback printer that spec 0.2 excludes entirely: there is none, and items whose only printer is
     * deleted print NOWHERE until they are re-routed. So the response reports how many categories lose their only
     * printer, which is a different number from how many route here.
     */
    public function test_a_delete_reports_how_many_categories_lose_their_only_printer(): void
    {
        $printer = $this->printer();
        $other = $this->printer();
        // Three items over two categories, so the two figures cannot coincide: `clearedRoutes` counts
        // `menu_items_printers` ROWS (859 live, over 65 categories) and `orphanedCategories` counts categories.
        $this->section('Μόνο εδώ ' . bin2hex(random_bytes(2)), [$printer], items: 2);
        $this->section('Και αλλού ' . bin2hex(random_bytes(2)), [$printer, $other]);

        [$status, $payload] = $this->delete($printer);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(3, $payload['clearedRoutes'], 'three item rows, not two categories');
        $this->assertSame(1, $payload['orphanedCategories'], 'and one category left with no printer at all');
    }

    /**
     * A category that reaches this printer through its section's list, over items that name nothing, is routed
     * here, and whether it is orphaned depends on what ELSE its items inherit. `$shared`'s section names the
     * printer and a second one, so the second keeps it printing; `$alone`'s names only this one, and so does the
     * third, whose second printer sits on an archived item. Counted over the
     * items' own lists alone, both would read as orphaned, because neither item names any printer of its own.
     */
    public function test_a_delete_counts_a_category_served_through_its_section_by_what_it_inherits(): void
    {
        $printer = $this->printer();
        $other = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $shared = MenuEntitiesTest::makeSection($this->em, $menu, 'Shared ' . bin2hex(random_bytes(2)), 1);
        $shared->setPrinters(new ArrayCollection([$printer, $other]));
        MenuEntitiesTest::makeItem($this->em, $shared, 'inherits both', 5.0, 1);
        $alone = MenuEntitiesTest::makeSection($this->em, $menu, 'Alone ' . bin2hex(random_bytes(2)), 2);
        $alone->setPrinters(new ArrayCollection([$printer]));
        MenuEntitiesTest::makeItem($this->em, $alone, 'inherits one', 5.0, 1);
        // Its only other printer is on an ARCHIVED item, which does not print: still left with nothing.
        $archivedOther = MenuEntitiesTest::makeSection($this->em, $menu, 'Archived other ' . bin2hex(random_bytes(2)), 3);
        $archivedOther->setPrinters(new ArrayCollection([$printer]));
        MenuEntitiesTest::makeItem($this->em, $archivedOther, 'inherits one', 5.0, 1);
        $gone = MenuEntitiesTest::makeItem($this->em, $archivedOther, 'archived, names the other', 5.0, 2);
        $gone->setIsArchived(true);
        $gone->setPrinters(new ArrayCollection([$other]));
        $this->em->flush();

        [$status, $payload] = $this->delete($printer);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(0, $payload['clearedRoutes'], 'no item names the printer itself: there is no item row to clear');
        $this->assertSame(2, $payload['orphanedCategories'], 'the two categories it alone served are left with nothing; the shared one is not');
    }

    /**
     * The count is of what is left **after** the delete, and the delete empties each item's own list of this
     * printer - so an item that names only this printer today inherits its section's list tomorrow. Four categories,
     * each a different shape, because each kills a different wrong answer:
     * - `$fallsBack`: the item names only `$printer`, the section names `$survivor`. Read before the delete, the item
     *   reports `$printer` alone and the category is counted stranded while it still prints.
     * - `$noFallback`: the item names only `$printer` and the section names nothing - stranded.
     * - `$fallbackIsItself`: the section names only `$printer`, so the fallback is also deleted - stranded.
     * - `$keepsOwn`: the item names `$printer` and `$survivor`, the section nothing, so it keeps its own - not stranded.
     */
    public function test_a_delete_counts_what_each_item_prints_on_after_it_not_before(): void
    {
        $printer = $this->printer();
        $survivor = $this->printer();
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $shapes = [
            'fallsBack' => [[$survivor], [$printer]],
            'noFallback' => [[], [$printer]],
            'fallbackIsItself' => [[$printer], [$printer]],
            'keepsOwn' => [[], [$printer, $survivor]],
        ];
        $position = 0;
        foreach ($shapes as $name => [$sectionList, $itemList]) {
            $section = MenuEntitiesTest::makeSection($this->em, $menu, $name . ' ' . bin2hex(random_bytes(2)), ++$position);
            $section->setPrinters(new ArrayCollection($sectionList));
            $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item', 5.0, 1);
            $item->setPrinters(new ArrayCollection($itemList));
        }
        $this->em->flush();

        [$status, $payload] = $this->delete($printer);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(4, $payload['clearedRoutes'], 'premise: all four items named the printer themselves');
        $this->assertSame(2, $payload['orphanedCategories'], 'only noFallback and fallbackIsItself are left with nothing');
    }

    // ---------------------------------------------------------------- the cache

    /**
     * Spec 1.8's single most likely silent omission. Every waiter app reads the floor's printers and routes
     * through `/admin/graph-ql?useCachedResults=true`, cached for 43,200 seconds, so a write that does not clear
     * APCu takes up to 12 hours to reach the floor -- a deleted printer keeps printing and a renamed one does not.
     *
     * Each write is asserted separately, because one clear for three writes would pass a single `+1` check.
     */
    public function test_every_write_clears_the_apcu_cache(): void
    {
        $cache = $this->container->get(ApcuCache::class);
        $printer = $this->printer();

        $before = $cache->clears;
        [$status, $payload] = $this->create($this->body());
        $this->assertSame(201, $status, json_encode($payload));
        $this->assertSame($before + 1, $cache->clears, 'create');

        $before = $cache->clears;
        [$status] = $this->update($printer, ['name' => $this->label()]);
        $this->assertSame(200, $status);
        $this->assertSame($before + 1, $cache->clears, 'rename');

        $before = $cache->clears;
        [$status] = $this->update($printer, ['isUtilityPrinter' => true]);
        $this->assertSame(200, $status);
        $this->assertSame($before + 1, $cache->clears, 'a save with no rename');

        $before = $cache->clears;
        [$status] = $this->delete($printer);
        $this->assertSame(200, $status);
        $this->assertSame($before + 1, $cache->clears, 'delete');

        // A refusal writes nothing, so it must not clear the store either: a clear with no write is a cache miss
        // for every waiter app on the floor and nothing to show for it.
        $before = $cache->clears;
        $this->create($this->body(['name' => '']));
        $this->assertSame($before, $cache->clears, 'a 422 clears nothing');
    }

    /**
     * A PUT that carries no changeable key writes nothing AND clears nothing.
     *
     * The clear is not free: every waiter app reads the floor's printers and routes through
     * `/admin/graph-ql?useCachedResults=true` with a 43,200-second TTL, so emptying the store for a no-op sends
     * every tablet on the floor back to the database for an answer that did not change.
     */
    public function test_a_put_that_changes_nothing_writes_nothing_and_clears_nothing(): void
    {
        $cache = $this->container->get(ApcuCache::class);
        $printer = $this->printer(utility: true);
        $before = $this->rowOf($printer->getId());
        $clears = $cache->clears;

        [$status, $payload] = $this->update($printer, []);

        $this->assertSame(200, $status, json_encode($payload));
        $this->assertSame(0, $payload['movedJobs']);
        $this->assertSame($before, $this->rowOf($printer->getId()), 'not one column moved');
        $this->assertSame($clears, $cache->clears, 'and the floor was not sent back to the database for nothing');
    }

    // ---------------------------------------------------------------- the repository

    /** `renamePrinter()` reports the rows it moved, and moves none for a name nothing carries. */
    public function test_rename_printer_reports_the_rows_it_moved(): void
    {
        $jobs = $this->em->getRepository(PrintJob::class);
        $old = $this->label();
        $this->job($old);
        $this->job($old, PrintJobStatus::failed, '-3 days');
        $new = $this->label();

        $this->assertSame(0, $jobs->renamePrinter($this->label(), $new), 'a name no job carries moves nothing');
        $this->assertSame(2, $jobs->renamePrinter($old, $new));
        $this->assertSame(0, $this->jobsNamed($old));
        $this->assertSame(2, $this->jobsNamed($new));
    }
}
