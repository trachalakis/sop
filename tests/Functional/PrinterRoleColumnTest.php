<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\Support\DatabaseTestCase;

/**
 * `printers.role` (spec 2026-10-30-printers-page-design 1.1): it round-trips through the database, is NOT NULL with
 * the documented default, and writing it never writes the legacy booleans. Every row is seeded here under a name no
 * real printer has; the install's printers are live data, and the transaction DatabaseTestCase opens is rolled back.
 */
final class PrinterRoleColumnTest extends DatabaseTestCase
{
    private function printer(bool $receipt = false, bool $utility = false): Printer
    {
        $printer = new Printer();
        $printer->setName('label-' . bin2hex(random_bytes(4)));
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter($utility);
        // setHasReceiptPrinter() assigns a dynamic property, so no setter can initialise isReceiptPrinter.
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, $receipt);

        return $printer;
    }

    private function reload(Printer $printer): Printer
    {
        $this->em->flush();
        $id = $printer->getId();
        $this->em->clear();
        $found = $this->em->find(Printer::class, $id);
        $this->assertNotNull($found);

        return $found;
    }

    /** @return array<string, array{PrinterRole}> */
    public static function roles(): array
    {
        return array_combine(
            array_map(static fn (PrinterRole $r) => $r->value, PrinterRole::cases()),
            array_map(static fn (PrinterRole $r) => [$r], PrinterRole::cases())
        );
    }

    #[DataProvider('roles')]
    public function test_a_printer_round_trips_each_role_without_touching_the_booleans(PrinterRole $role): void
    {
        // `bill` is only a legal role for a receipt printer (getRole() enforces it), so that case seeds one.
        $receipt = $role === PrinterRole::bill;
        $printer = $this->printer($receipt, true);
        $printer->setRole($role);
        $this->em->persist($printer);

        $found = $this->reload($printer);

        // The raw column, not getRole(): for a receipt printer getRole() says bill whatever was persisted.
        $this->assertSame(
            $role->value,
            $this->em->getConnection()->fetchOne('SELECT role FROM printers WHERE id = ?', [$found->getId()]),
            'the column holds the role that was set'
        );
        $this->assertSame($role, $found->getRole());
        $this->assertSame($receipt, $found->getIsReceiptPrinter(), 'is_receipt_printer is stored as it was');
        $this->assertTrue($found->getIsUtilityPrinter(), 'is_utility_printer is stored as it was');
    }

    public function test_a_printer_that_never_set_a_role_is_stored_as_kitchen(): void
    {
        $printer = $this->printer();
        $this->em->persist($printer);

        $this->assertSame(PrinterRole::kitchen, $this->reload($printer)->getRole());
    }

    /**
     * A legacy page can flip is_receipt_printer without touching `role`, so the database can hold a pair the entity
     * calls illegal. Loaded from the database, getRole() still reports the legal one in both directions.
     */
    public function test_a_stored_role_that_disagrees_with_the_receipt_boolean_reads_back_as_the_legal_one(): void
    {
        $plain = $this->printer(false, false);
        $receipt = $this->printer(true, false);
        $this->em->persist($plain);
        $this->em->persist($receipt);
        $this->em->flush();
        $plainId = $plain->getId();
        $receiptId = $receipt->getId();

        $connection = $this->em->getConnection();
        $connection->executeStatement("UPDATE printers SET role = 'bill' WHERE id = ?", [$plainId]);
        $connection->executeStatement("UPDATE printers SET role = 'bar' WHERE id = ?", [$receiptId]);
        $this->em->clear();

        $this->assertSame(PrinterRole::kitchen, $this->em->find(Printer::class, $plainId)->getRole());
        $this->assertSame(PrinterRole::bill, $this->em->find(Printer::class, $receiptId)->getRole());
    }

    /** Normalised on write: the column, not just getRole(), holds the legal role, so DQL and GROUP BY agree. */
    public function test_the_column_holds_the_normalised_role(): void
    {
        $receipt = $this->printer(true, false);
        $receipt->setRole(PrinterRole::kitchen);
        $plain = $this->printer(false, false);
        $plain->setRole(PrinterRole::bill);
        $this->em->persist($receipt);
        $this->em->persist($plain);
        $this->em->flush();

        $connection = $this->em->getConnection();
        $this->assertSame('bill', $connection->fetchOne('SELECT role FROM printers WHERE id = ?', [$receipt->getId()]));
        $this->assertSame('kitchen', $connection->fetchOne('SELECT role FROM printers WHERE id = ?', [$plain->getId()]));
    }

    public function test_the_column_is_not_null_with_the_documented_default(): void
    {
        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT data_type, character_maximum_length, is_nullable, column_default
             FROM information_schema.columns WHERE table_name = 'printers' AND column_name = 'role'"
        );

        $this->assertNotFalse($row, 'printers.role exists; run migrations/add_printer_role.php');
        $this->assertSame('character varying', $row['data_type']);
        $this->assertSame(16, (int) $row['character_maximum_length']);
        $this->assertSame('NO', $row['is_nullable']);
        $this->assertStringStartsWith("'kitchen'", (string) $row['column_default']);
    }

    public function test_the_database_refuses_a_null_role_and_fills_the_default_when_none_is_given(): void
    {
        $connection = $this->em->getConnection();
        $name = 'label-' . bin2hex(random_bytes(4));

        $connection->executeStatement('INSERT INTO printers (name, printer_address) VALUES (?, ?)', [$name, '10.0.0.1']);
        $this->assertSame(
            'kitchen',
            $connection->fetchOne('SELECT role FROM printers WHERE name = ?', [$name]),
            'an insert that names no role gets kitchen'
        );

        // Inside the test's transaction a failing statement would abort it, so run the refusal under a savepoint.
        $connection->executeStatement('SAVEPOINT null_role');
        try {
            $connection->executeStatement(
                'INSERT INTO printers (name, printer_address, role) VALUES (?, ?, NULL)',
                ['label-' . bin2hex(random_bytes(4)), '10.0.0.1']
            );
            $this->fail('a NULL role must be refused');
        } catch (\Doctrine\DBAL\Exception\NotNullConstraintViolationException) {
            $this->addToAssertionCount(1);
        } finally {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT null_role');
        }
    }
}
