<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryExtra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../migrations/lib/old_price_format.php';

/**
 * The arithmetic behind `migrations/convert_2023_order_entries_to_current_price_format.php`.
 *
 * The migration backfills 101,900 rows of historical money, so the thing worth testing is not that it runs but
 * that its two halves are right: that `currentLineTotal()` is a faithful mirror of `OrderEntry::getPrice()`, and
 * that `invertOldLineTotal()` recovers a unit price the mirror turns back into the stored total.
 *
 * The first of those is the drift guard. If `getPrice()` is ever changed, the mirror in
 * `migrations/lib/old_price_format.php` is wrong and this file is what says so — which matters because the
 * migration has already been run by then, and a silent change would mean the converted rows no longer reproduce
 * the totals they were verified against.
 *
 * The shapes below are not invented: every one of them appears in the old era, and the awkward ones are the rows
 * the dry run reported by id.
 */
final class OldPriceFormatTest extends TestCase
{
    /**
     * Every shape in the old era: [label, menuItemPrice, quantity, weight, discount, extras].
     *
     * @return array<string, array{float, int, ?int, float, float[]}>
     */
    public static function shapes(): array
    {
        return [
            'plain single item'          => [1.50, 1, null, 0.0, []],
            'quantity above one'        => [1.50, 7, null, 0.0, []],
            'a weight under a kilo'     => [24.00, 1, 650, 0.0, []],
            'a weight over a kilo'      => [24.00, 1, 1400, 0.0, []],
            'a weight of exactly a kilo' => [24.00, 2, 1000, 0.0, []],
            'an extra that costs money' => [2.00, 1, null, 0.0, [0.50]],
            'several extras'            => [2.00, 3, null, 0.0, [0.50, 1.20]],
            // Entry 743 of the old era: item 2 at 9.50 with a -3.50 extra, stored as 6.00.
            'a negative extra'          => [9.50, 1, null, 0.0, [-3.50]],
            'a discount'                => [10.50, 2, null, 1.50, []],
            // Entry 22407: a negative discount is a surcharge, and inverting it recovers a negative unit price.
            'a negative discount'       => [-4.00, 2, null, -20.0, []],
            'a complimentary item'      => [0.0, 1, null, 0.0, []],
            'everything at once'        => [18.00, 3, 820, 2.40, [0.50, -1.00]],
            // A raw total landing exactly on a 10-cent half case, where round() has to break the tie.
            'a half case'               => [1.05, 1, null, 0.0, []],
            // Weight 1 g is in the old-era data, and it is where getPrice()'s two weight branches stop agreeing:
            // written the "obvious" way as `$price * $weight / 1000` this line totals 0.10 instead of 0.00. The
            // difference is a float artefact in the 15th digit that survives round(..., 1) as a whole 10 cents,
            // which is why the mirror must copy the branches literally and why this shape is in the list.
            'a weight where the branches diverge' => [50.00, 1, 1, 0.0, []],
            'the same, at a quantity'             => [50.00, 3, 1, 0.0, []],
        ];
    }

    /** @param float[] $extras */
    #[DataProvider('shapes')]
    public function test_the_mirror_matches_the_entity(float $menuItemPrice, int $quantity, ?int $weight, float $discount, array $extras): void
    {
        $entry = $this->entry($menuItemPrice, $quantity, $weight, $discount, $extras);

        $this->assertSame(
            $entry->getPrice(),
            currentLineTotal($menuItemPrice, $quantity, $weight, $discount, array_sum($extras)),
            'the migration computes a different line total from OrderEntry::getPrice()'
        );
    }

    /** @param float[] $extras */
    #[DataProvider('shapes')]
    public function test_the_inversion_recovers_a_unit_price_that_reproduces_the_total(float $menuItemPrice, int $quantity, ?int $weight, float $discount, array $extras): void
    {
        $sumExtras = array_sum($extras);
        // The stored total an old row would have held for this shape.
        $stored = currentLineTotal($menuItemPrice, $quantity, $weight, $discount, $sumExtras);

        $recovered = invertOldLineTotal($stored, $quantity, $weight, $discount, $sumExtras);

        $this->assertNotNull($recovered);
        $this->assertTrue(
            oldRowRoundTrips($stored, $recovered, $quantity, $weight, $discount, $sumExtras),
            sprintf('recovered %.6f does not reproduce the stored total %.2f', $recovered, $stored)
        );
        // And the recovered unit, put through the real entity, gives the stored total back.
        $this->assertSame($stored, $this->entry($recovered, $quantity, $weight, $discount, $extras)->getPrice());
    }

    public function test_a_weight_of_zero_is_treated_as_no_weight(): void
    {
        // Seven old rows carry weight 0 and 53 modern ones do. The entity's guard is `!= null` — LOOSE — so 0
        // means "no weight" there, and both halves of this file have to agree with it. This test used to pin the
        // inverse only, which let the forward function scale a zero-weight line to nothing undetected.
        $this->assertSame(
            invertOldLineTotal(5.0, 1, null, 0.0, 0.0),
            invertOldLineTotal(5.0, 1, 0, 0.0, 0.0)
        );
        $this->assertSame(
            currentLineTotal(50.0, 1, null, 0.0, 0.0),
            currentLineTotal(50.0, 1, 0, 0.0, 0.0),
            'a zero weight must not scale the line away'
        );
        // And against the authority itself, which is the only thing that settles it.
        $this->assertSame(
            $this->entry(50.0, 1, 0, 0.0, [])->getPrice(),
            currentLineTotal(50.0, 1, 0, 0.0, 0.0)
        );
        $this->assertSame(50.0, currentLineTotal(50.0, 1, 0, 0.0, 0.0));
    }

    public function test_a_quantity_of_zero_cannot_be_inverted(): void
    {
        // 1,611 old rows have it. No unit price can make a non-zero total out of zero items, which is why the
        // migration refuses to commit while such a row carries a discount.
        $this->assertNull(invertOldLineTotal(0.0, 0, null, 0.0, 0.0));
        $this->assertNull(invertOldLineTotal(50.0, 0, null, 0.0, 0.0));
    }

    public function test_a_quantity_of_zero_with_a_discount_is_negative_money_in_the_current_format(): void
    {
        // Entries 34415 and 36324. This is true of the live code today, with or without the migration, and is the
        // reason it reports them rather than pretending the conversion was clean.
        $this->assertSame(-50.0, $this->entry(0.0, 0, null, 50.0, [])->getPrice());
        $this->assertFalse(oldRowRoundTrips(0.0, 0.0, 0, null, 50.0, 0.0));
    }

    public function test_the_stored_total_is_what_the_old_rows_hold_to_ten_cents(): void
    {
        // Every old total is at 10-cent granularity because getPrice() rounds to one decimal, which is why
        // oldRowRoundTrips() compares at that precision and not at the cent.
        $this->assertSame(3.3, currentLineTotal(1.11, 3, null, 0.0, 0.0));
        $this->assertSame(3.3, round(3.33, 1));
    }

    /** @param float[] $extras */
    private function entry(float $menuItemPrice, int $quantity, ?int $weight, float $discount, array $extras): OrderEntry
    {
        $entry = new OrderEntry();
        $entry->setMenuItemPrice($menuItemPrice);
        $entry->setQuantity($quantity);
        $entry->setWeight($weight);
        $entry->setDiscount($discount);

        $extraEntities = [];
        foreach ($extras as $price) {
            $extra = new OrderEntryExtra();
            $extra->setPrice($price);
            $extraEntities[] = $extra;
        }
        $entry->setOrderEntryExtras($extraEntities);

        return $entry;
    }
}
