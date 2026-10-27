<?php

declare(strict_types=1);

/*
 * The 2023 order-entry price format, and how to convert it to the current one.
 *
 * Two formats exist in `order_entries`, with a six-month hole between them:
 *
 *   old      2023-05-05 → 2023-11-05   `menu_item_price` is 0 on every row; the money is in `price`
 *   (none)   2023-11-06 → 2024-05-15   no orders at all
 *   current  2024-05-16 → ...          `menu_item_price` holds the unit price; `price` is never written
 *
 * The old format stored the RESULT of the current formula; the current format stores its INPUTS. That is what
 * makes the conversion possible: `price` is the line total, confirmed against items whose unit price is known
 * (item 11 at 2.00 plus a 0.50 extra is stored as 2.50; item 2 at 9.50 with a -3.50 extra is stored as 6.00), and
 * it scales exactly with quantity.
 *
 * `OrderEntry::getPrice()` is the one authority for the forward direction. currentLineTotal() below mirrors it
 * line for line — deliberately NOT simplified, even where the algebra would allow it. The two weight branches are
 * algebraically `$price * $weight / 1000`, and writing them that way is wrong: over the 372 distinct weights in
 * the old era the two forms differ for 2.8 million unit prices, and at a weight of 1 g the difference survives
 * `round(..., 1)` as a whole 10 cents (€50.00 at 1 g totals 0.00 literally and 0.10 simplified). Both of those
 * shapes are in the test.
 * `tests/Functional/OldPriceFormatTest.php` pins the mirror against the real entity; if getPrice() ever changes,
 * that test fails and this function has to follow.
 */

/**
 * The line total the current code computes, mirroring `OrderEntry::getPrice()` exactly.
 *
 * @param float      $menuItemPrice the unit price (`order_entries.menu_item_price`)
 * @param float      $extras        the sum of this entry's `order_entry_extras.price`
 */
function currentLineTotal(float $menuItemPrice, int $quantity, ?int $weight, float $discount, float $extras): float
{
    $price = $menuItemPrice;

    // Mirrors getPrice()'s two branches verbatim. Both are algebraically `$price * $weight / 1000`, and that
    // simplification is what this code must NOT do: it changes the result in the last bits for some weights.
    //
    // The guard is `null or 0`, not `not null`: the entity writes `if ($this->weight != null)`, a LOOSE
    // comparison, so a weight of 0 means "no weight" there. A strict `!== null` here applied the adjustment and
    // scaled the line to nothing — unfaithful for the 7 zero-weight rows in the old era and the 53 in the modern
    // one. `invertOldLineTotal()` below had it right from the start; this is the half that did not.
    if ($weight !== null && $weight !== 0) {
        if ($weight < 1000) {
            $price -= ($price * ((1000 - $weight) / 1000));
        } else {
            $price += $price * (($weight - 1000) / 1000);
        }
    }

    $price = $price + $extras;

    return round(($quantity * $price) - $discount, 1);
}

/**
 * The unit price that makes currentLineTotal() reproduce an old row's stored total, or null when none can.
 *
 * Inverting the formula: the stored total is `quantity * (unit adjusted for weight + extras) - discount`, so the
 * unit before the weight adjustment is `((total + discount) / quantity - extras)`, un-scaled by `weight / 1000`.
 *
 * Returns null for `quantity = 0`, where no unit price can produce a non-zero total — 1,611 old rows have it,
 * and two of those carry a discount, which is why the migration has something to refuse (see its header).
 * A zero or null weight is treated as "no weight adjustment", which is what getPrice() does with null and what
 * the seven weight-0 rows need to round-trip.
 */
function invertOldLineTotal(float $storedTotal, int $quantity, ?int $weight, float $discount, float $extras): ?float
{
    if ($quantity === 0) {
        return null;
    }

    $unit = (($storedTotal + $discount) / $quantity) - $extras;

    if ($weight !== null && $weight !== 0) {
        $unit = $unit * 1000.0 / $weight;
    }

    return $unit;
}

/**
 * Whether a converted row reproduces its stored total, to the 10 cents `getPrice()` rounds to.
 *
 * The comparison is against the stored `price` rounded the same way, because every old total is already at
 * 10-cent granularity (checked: 0 of 101,900 rows are finer).
 */
function oldRowRoundTrips(float $storedTotal, float $menuItemPrice, int $quantity, ?int $weight, float $discount, float $extras): bool
{
    return currentLineTotal($menuItemPrice, $quantity, $weight, $discount, $extras) === round($storedTotal, 1);
}
