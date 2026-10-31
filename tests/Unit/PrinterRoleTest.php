<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pure unit (spec 2026-10-30-printers-page-design 1.1). `role` is a label: it never writes either legacy boolean, and
 * `bill` agrees with `is_receipt_printer` in both directions. The fixture writes `isReceiptPrinter` through
 * `setIsReceiptPrinter()`, which replaced `setHasReceiptPrinter()` -- that one assigned a dynamic property, so the
 * typed one stayed uninitialised. Reflection is still how the stored `role` is READ, past getRole()'s projection.
 */
final class PrinterRoleTest extends TestCase
{
    /** What setRole() put in the column, bypassing getRole()'s projection. */
    private function stored(Printer $printer): PrinterRole
    {
        return (new ReflectionProperty(Printer::class, 'role'))->getValue($printer);
    }

    private function printer(bool $receipt, bool $utility, PrinterRole $stored = PrinterRole::kitchen): Printer
    {
        $printer = new Printer();
        // Before setRole(), which reads it: on a bare new Printer() the property is uninitialised.
        $printer->setIsReceiptPrinter($receipt);
        $printer->setIsUtilityPrinter($utility);
        $printer->setRole($stored);

        return $printer;
    }

    public function test_a_receipt_printer_is_the_bill_role(): void
    {
        $printer = $this->printer(true, false);

        $this->assertSame(PrinterRole::bill, PrinterRole::forPrinter($printer));
        $this->assertSame(PrinterRole::bill, $printer->getRole());
    }

    public function test_a_utility_printer_is_not_the_bill_role(): void
    {
        $printer = $this->printer(false, true);

        $this->assertSame(PrinterRole::kitchen, PrinterRole::forPrinter($printer));
        $this->assertSame(PrinterRole::kitchen, $printer->getRole());
    }

    public function test_a_plain_printer_is_the_kitchen_role(): void
    {
        $printer = $this->printer(false, false);

        $this->assertSame(PrinterRole::kitchen, PrinterRole::forPrinter($printer));
        $this->assertSame(PrinterRole::kitchen, $printer->getRole());
    }

    public function test_a_bar_printer_keeps_its_stored_role(): void
    {
        $printer = $this->printer(false, false, PrinterRole::bar);

        $this->assertSame(PrinterRole::bar, PrinterRole::forPrinter($printer));
        $this->assertSame(PrinterRole::bar, $printer->getRole());
    }

    /** @return array<string, array{bool, bool}> */
    public static function booleanPairs(): array
    {
        return [
            'neither' => [false, false],
            'utility only' => [false, true],
            'receipt only' => [true, false],
            'both' => [true, true],
        ];
    }

    /**
     * The Global Constraint, and the reason the column may exist: the shopping-lists app finds its printer through
     * is_utility_printer, so a role write that touched either boolean would silently break it.
     */
    #[DataProvider('booleanPairs')]
    public function test_setting_a_role_leaves_both_legacy_booleans_untouched(bool $receipt, bool $utility): void
    {
        foreach (PrinterRole::cases() as $role) {
            $printer = $this->printer($receipt, $utility);

            $printer->setRole($role);

            // getRole() is the stored label projected onto the one legal pair: bill iff receipt printer.
            $expected = $receipt ? PrinterRole::bill : ($role === PrinterRole::bill ? PrinterRole::kitchen : $role);
            $this->assertSame($expected, $printer->getRole(), "the {$role->value} role is stored");
            $this->assertSame($receipt, $printer->getIsReceiptPrinter(), "setting {$role->value} must not write is_receipt_printer");
            $this->assertSame($utility, $printer->getIsUtilityPrinter(), "setting {$role->value} must not write is_utility_printer");
        }
    }

    /**
     * `bill` iff is_receipt_printer. forPrinter() reads the boolean, so a printer whose boolean was changed by a legacy
     * page reports bill whatever role is stored, and a stored `bill` on a printer that is no longer a receipt printer
     * does not.
     */
    public function test_the_bill_role_and_the_receipt_boolean_agree_in_both_directions(): void
    {
        foreach ([true, false] as $receipt) {
            foreach ([false, true] as $utility) {
                foreach (PrinterRole::cases() as $stored) {
                    $printer = $this->printer($receipt, $utility, $stored);

                    $case = sprintf('receipt=%s utility=%s stored=%s', var_export($receipt, true), var_export($utility, true), $stored->value);

                    $this->assertSame($receipt, $printer->getRole() === PrinterRole::bill, "getRole(): $case");
                    $this->assertSame($receipt, PrinterRole::forPrinter($printer) === PrinterRole::bill, "forPrinter(): $case");
                    $this->assertSame($printer->getRole(), PrinterRole::forPrinter($printer), "the two accessors agree: $case");
                }
            }
        }
    }

    /**
     * An illegal state (a `bill` that is not a receipt printer) is unreachable through the entity's API: setRole(bill)
     * on a non-receipt printer is accepted but does not round-trip, and nothing else changes.
     */
    public function test_setting_bill_on_a_non_receipt_printer_does_not_round_trip(): void
    {
        $printer = $this->printer(false, true);

        $printer->setRole(PrinterRole::bill);

        $this->assertSame(PrinterRole::kitchen, $printer->getRole());
        $this->assertSame(PrinterRole::kitchen, PrinterRole::forPrinter($printer));
        $this->assertFalse($printer->getIsReceiptPrinter(), 'setRole(bill) must not turn the receipt boolean on');
        $this->assertTrue($printer->getIsUtilityPrinter());
    }

    public function test_a_receipt_printer_reports_bill_whatever_role_is_stored(): void
    {
        foreach (PrinterRole::cases() as $stored) {
            $this->assertSame(PrinterRole::bill, $this->printer(true, false, $stored)->getRole(), $stored->value);
        }
    }

    /**
     * The stored value, not the projection, so the column, DQL and GROUP BY agree with getRole(): setRole() normalises
     * toward the boolean on write, and never the other way.
     */
    public function test_setting_a_role_stores_the_value_getRole_would_report(): void
    {
        $cases = [
            // receipt, asked for, stored
            [true, PrinterRole::kitchen, PrinterRole::bill],
            [true, PrinterRole::bar, PrinterRole::bill],
            [true, PrinterRole::bill, PrinterRole::bill],
            [false, PrinterRole::bill, PrinterRole::kitchen],
            [false, PrinterRole::bar, PrinterRole::bar],
            [false, PrinterRole::kitchen, PrinterRole::kitchen],
        ];
        foreach ($cases as [$receipt, $asked, $expected]) {
            foreach ([false, true] as $utility) {
                $printer = $this->printer($receipt, $utility);

                $printer->setRole($asked);

                $label = sprintf('receipt=%s asked=%s', var_export($receipt, true), $asked->value);
                $this->assertSame($expected, $this->stored($printer), "stored: $label");
                $this->assertSame($expected, $printer->getRole(), "reported: $label");
                $this->assertSame($receipt, $printer->getIsReceiptPrinter(), "is_receipt_printer untouched: $label");
                $this->assertSame($utility, $printer->getIsUtilityPrinter(), "is_utility_printer untouched: $label");
            }
        }
    }
}
