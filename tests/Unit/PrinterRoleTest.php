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
 * `bill` agrees with `is_receipt_printer` in both directions. `Printer` has no setter for `isReceiptPrinter`
 * (`setHasReceiptPrinter()` assigns a dynamic property), so the fixture sets both booleans by reflection.
 */
final class PrinterRoleTest extends TestCase
{
    private function printer(bool $receipt, bool $utility, PrinterRole $stored = PrinterRole::kitchen): Printer
    {
        $printer = new Printer();
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, $receipt);
        $printer->setIsUtilityPrinter($utility);
        $printer->setRole($stored);

        return $printer;
    }

    public function test_a_receipt_printer_is_the_bill_role(): void
    {
        $this->assertSame(PrinterRole::bill, PrinterRole::forPrinter($this->printer(true, false)));
    }

    public function test_a_utility_printer_is_not_the_bill_role(): void
    {
        $this->assertSame(PrinterRole::kitchen, PrinterRole::forPrinter($this->printer(false, true)));
    }

    public function test_a_plain_printer_is_the_kitchen_role(): void
    {
        $this->assertSame(PrinterRole::kitchen, PrinterRole::forPrinter($this->printer(false, false)));
    }

    public function test_a_bar_printer_keeps_its_stored_role(): void
    {
        $this->assertSame(PrinterRole::bar, PrinterRole::forPrinter($this->printer(false, false, PrinterRole::bar)));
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

            $this->assertSame($role, $printer->getRole(), "the {$role->value} role is stored");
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

                    $this->assertSame(
                        $receipt,
                        PrinterRole::forPrinter($printer) === PrinterRole::bill,
                        sprintf('receipt=%s utility=%s stored=%s', var_export($receipt, true), var_export($utility, true), $stored->value)
                    );
                }
            }
        }
    }
}
