<?php

declare(strict_types=1);

namespace Application\Services;

use InvalidArgumentException;

/**
 * The money of an order, in SQL.
 *
 * There is no `price` column on `orders`: every sales figure in this application is derived from
 * `Domain\Entities\OrderEntry::getPrice()`, which the legacy `/admin/report` runs in PHP over a hydrated
 * trading day. The Reports page is asked for a month (32,571 entries in the heaviest one) plus a comparison
 * month, plus hourly buckets and a per-waiter split, so it computes the same money in the database instead.
 *
 * That makes this file the one place where the formula exists twice, which is the one thing worth guarding:
 * `tests/Functional/ReportMoneyTest.php` pins these expressions against the hydrated entity, line by line and
 * order by order, over the whole of 2024-08. If `getPrice()` is ever changed, that test fails and this file has
 * to follow. Every aggregate on the new screen is built from these methods and never from its own copy --
 * including `cancelledAmount()`, which mirrors a *different* legacy formula and documents why.
 *
 * ## What it mirrors
 *
 *     $price = $this->menuItemPrice;
 *     if ($this->weight != null) {                                      // loose: 0 is "no weight"
 *         if ($this->weight < 1000) { $price -= ($price * ((1000 - $this->weight) / 1000)); }
 *         else                      { $price += $price * (($this->weight - 1000) / 1000); }
 *     }
 *     foreach ($this->orderEntryExtras as $x) { $price = $price + $x->getPrice(); }
 *     return round(($this->quantity * $price) - $this->discount, 1);
 *
 * Three details in there are load-bearing, and all three cost 10 cents a line to get wrong:
 *
 *  - **`!= null` is a loose comparison**, so a weight of 0 skips the adjustment exactly as a NULL does. 53
 *    entries in the modern era carry weight 0 (three of them in 2024-08); read strictly they would each lose
 *    their whole line. `migrations/lib/old_price_format.php` read it strictly until f9ea9e0 and so disagreed
 *    with the entity on exactly those rows; the entity is the authority both files mirror.
 *  - **The two weight branches are written out literally.** They are algebraically `$price * $weight / 1000`,
 *    and writing them that way is wrong: across the 372 distinct weights in the historical data the two forms
 *    differ for 2.8 million unit prices, and at a weight of 1 g the difference survives `round($x, 1)` as a
 *    whole 10 cents (50.00 at 1 g totals 0.00 literally and 0.10 simplified).
 *  - **The arithmetic is `double precision` throughout, in PHP's order.** PHP floats and Postgres doubles are
 *    both IEEE-754, so the two implementations agree bit for bit as long as no step is reordered and nothing
 *    becomes `numeric` before the rounding. The integer divisions are cast, or Postgres would compute
 *    `(1000 - 650) / 1000` as integer 0.
 *
 * The one deliberate departure: PHP folds the extras into the unit price one at a time, and this expression
 * adds their sum. Float addition is not associative, so the two can differ in the last bits -- but not at this
 * precision. 5,679 entries carry two or more extras (4,722 with two, 861 with three, 93 with four, 3 with
 * five), 3,667 of them in the modern era, and 522 extras carry a negative price; **every permutation** of the
 * sequential fold gives the same rounded line total for every one of those rows. It cannot do otherwise: the
 * fold's orderings differ by a few parts in 10^16, a line total is rounded to 10 cents, and the rounding
 * boundary is 5 cents away.
 *
 * ## The rounding, which is the whole difficulty
 *
 * A line total is `round($x, 1)` -- 10 cents, not the cent -- and PHP 8.4 rounds **the shortest decimal that
 * identifies the double**, half away from zero. Postgres has no `round(double precision, int)`, so getting to
 * one decimal needs a conversion, and the obvious ones do not agree with PHP:
 *
 *  - `round($x::numeric, 1)` goes through `%.15g` first, which invents a tie that is not there: the double
 *    25.549999999999997 (70.00 at 365 g, entry 165105) becomes 25.55 and rounds up, while PHP gives 25.5.
 *    Measured: 44 of 32,571 lines in 2024-08, and 20,000 of 238,664 adversarial values.
 *  - Scaling in floating point (`floor(abs($x) * 10 + 0.5) / 10`) loses the other way: 13.649999999999999
 *    (42.00 at 325 g, entry 165165) times 10 lands exactly on 136.5 and rounds up, while PHP gives 13.6.
 *
 * `$x::text::numeric` is the one that matches. Postgres has printed the shortest round-tripping decimal since
 * version 12, which is the same decimal PHP's `round()` works on, and `round(numeric, 1)` goes half away from
 * zero as PHP does. It agrees with PHP on all 238,664 adversarial values (every 10-cent tie up to 2,000, their
 * double neighbours, and 180,000 random values) and on all 267,041 entries of the modern era.
 *
 * The text is printed by the session, so this depends on `extra_float_digits >= 1`, which has been the default
 * since Postgres 12. At 0 the server prints 15 digits and a double a hair under a tie starts rounding up again;
 * `ReportMoneyTest::test_the_session_prints_doubles_at_full_precision` is the guard for that.
 *
 * ## Summing
 *
 * `Order::getPrice()` rounds every line, sums the rounded lines and rounds again, and `orderTotal()` does the
 * same. Three lines of 1.05 are 3.3 that way and 3.2 if the raw sum is rounded once, so the order of rounding
 * and summing is not a detail either. Sales over a period is `sum(orderTotal(...))`, which is what the legacy
 * `OrdersReportService` accumulates (it sums `Order::getPrice()` and never rounds the result); summing
 * `lineTotal()` straight over the period would skip the per-order rounding and drift from the legacy page.
 */
final class ReportSql
{
    /**
     * `folded()`'s two halves: every character the fold rewrites, and what it rewrites each one to.
     *
     * The eleven accented Greek vowels, the final sigma and the twenty-seven Latin-1 letters that decompose map
     * one to one; the nine combining marks Greek decomposes into have no counterpart, which is how
     * `translate()` is told to delete them. The Latin half is not decoration: one real cancellation reads
     * `akurö`, someone keying `ακυρο` on a keyboard that was not Greek, and `text.js` folds that to `akuro`.
     */
    private const FOLD_FROM = 'άέήίόύώΐΰϊϋς'
        . 'àáâãäåçèéêëìíîïñòóôõöùúûüýÿ'
        . "\u{0300}\u{0301}\u{0304}\u{0306}\u{0308}\u{0313}\u{0314}\u{0342}\u{0345}";
    private const FOLD_TO = 'αεηιουωιυιυσ'
        . 'aaaaaaceeeeiiiinooooouuuuyy';

    /** The aliases this class introduces of its own, kept odd enough not to collide with a caller's. */
    private const EXTRAS_ALIAS = 'report_extra';
    private const ENTRY_ALIAS = 'report_entry';
    private const CANCELLATIONS_ALIAS = 'report_cancellation';

    /**
     * One `order_entries` row's total, rounded to 10 cents: the SQL of `OrderEntry::getPrice()`.
     *
     * Includes the row's extras as a correlated subquery, so the caller only has to have `order_entries` in
     * scope under `$entryAlias`.
     */
    public static function lineTotal(string $entryAlias = 'e'): string
    {
        return self::line(self::alias($entryAlias));
    }

    /** The expression itself, over an alias already checked (or one of this class's own). */
    private static function line(string $e): string
    {
        $x = self::EXTRAS_ALIAS;

        // getPrice()'s two branches, verbatim. `weight != null` in PHP is false for 0 as well as for NULL.
        $unit = "CASE
                WHEN {$e}.weight IS NULL OR {$e}.weight = 0 THEN {$e}.menu_item_price
                WHEN {$e}.weight < 1000
                    THEN {$e}.menu_item_price - ({$e}.menu_item_price * ((1000 - {$e}.weight)::double precision / 1000::double precision))
                ELSE {$e}.menu_item_price + ({$e}.menu_item_price * (({$e}.weight - 1000)::double precision / 1000::double precision))
            END";

        $extras = "COALESCE((
                SELECT sum({$x}.price) FROM order_entry_extras {$x} WHERE {$x}.order_entry_id = {$e}.id
            ), 0::double precision)";

        // The extras go on the unit price, before the quantity; the discount comes off the line.
        //
        // `discount` is nullable in the schema (none of 368,942 rows is NULL today), and a NULL subtracted would
        // make the whole line NULL, which `sum()` drops in silence -- from the sales, the KPIs and every waiter's
        // figures. `OrderEntry` maps the column as a non-nullable `float`, so a NULL is a TypeError in PHP and
        // there is no behaviour of `getPrice()`'s for this to mirror: the COALESCE is not parity, it is a refusal
        // to drop a line of money.
        $raw = "({$e}.quantity::double precision * (({$unit}) + {$extras})) - COALESCE({$e}.discount, 0::double precision)";

        return self::roundToTenCents($raw);
    }

    /**
     * An order's total, rounded to 10 cents: the SQL of `Order::getPrice()`, which sums the rounded lines and
     * rounds the sum. An order with no entries is 0.00, as the entity's `$cost = 0` makes it.
     */
    public static function orderTotal(string $orderAlias = 'o'): string
    {
        $o = self::alias($orderAlias);
        $e = self::ENTRY_ALIAS;
        $line = self::line($e);

        $sum = "(SELECT sum({$line}) FROM order_entries {$e} WHERE {$e}.order_id = {$o}.id)";

        return self::roundToTenCents("COALESCE({$sum}, 0::double precision)");
    }

    /**
     * What one `order_entries` row's cancellations cost, in SQL: the unit price without the line discount,
     * times the number of cancellation rows -- `OrdersReportService::buildReport()`'s `cancellationsCost`
     * contribution for that entry, and 0 for an entry nothing was cancelled from.
     *
     * This is **not** `lineTotal()` with a different discount. The legacy formula the owner's page prints
     * reads the same three columns and reads two of them differently, and spec 1.3 pins the new screen to it
     * ("the amount follows the legacy formula"), so the departures are mirrored rather than corrected:
     *
     *  - **The weight guard is strict** (`$weight !== null`), where `getPrice()`'s is loose. So a weight of 0
     *    multiplies the unit price by 0 here and is ignored there. 53 entries in the modern era carry weight 0.
     *  - **The weight adjustment is the simplified `price * weight / 1000`**, not `getPrice()`'s two written-out
     *    branches, which differ from it in the last bits (see the class docblock) -- and nothing rounds here, so
     *    that difference survives into the figure instead of being absorbed by `round($x, 1)`.
     *
     * Both make the cancelled amount disagree with the money the same line contributed to sales. That is the
     * legacy page's arithmetic, it is what the owner has been reading, and the spec's anti-goal is a figure that
     * *disagrees* with the old page -- so the mirror is the point. `ReportServiceTest` pins this against
     * `OrdersReportService` over seeded entries, as `ReportMoneyTest` pins the two methods above against the
     * entity; both were also checked against the whole of 2024-08, where the two implementations agree to the
     * bit (3257.9250000000002 either way over 3,003 historical cancellations' month).
     *
     * A cancelled line stays in sales whatever this says: cancellations are reported beside the money, never
     * deducted from it (spec 1.3).
     */
    public static function cancelledAmount(string $entryAlias = 'e'): string
    {
        $e = self::alias($entryAlias);
        $c = self::CANCELLATIONS_ALIAS;

        $count = "(SELECT count(*) FROM order_entry_cancellations {$c} WHERE {$c}.order_entry_id = {$e}.id)";

        // `$unit * $count`, as the legacy service multiplies -- not a sum over the cancellation rows, which
        // adds the same double n times and need not land on the same bits.
        return '(' . self::cancelledUnit($e) . " * ({$count})::double precision)";
    }

    /**
     * What **one** cancellation of an `order_entries` row costs: the amount above with the row count factored
     * out, for the caller that lists the cancellations one by one rather than totalling them.
     *
     * The same legacy departures apply, because it is the same expression: the strict weight guard and the
     * simplified weight product documented on `cancelledAmount()`. It exists so the list and the card cannot
     * drift -- the card is this expression times the row count, and the list is this expression per row. The
     * two sums agree to a float's last bits rather than to the bit, which is `n` additions of a double against
     * one multiplication by `n`; a line total is published to 10 cents, so that difference is invisible at the
     * precision the screen reads (`ReportServiceTest` pins the list against the card).
     */
    public static function cancelledUnit(string $entryAlias = 'e'): string
    {
        $e = self::alias($entryAlias);
        $x = self::EXTRAS_ALIAS;

        // The strict guard and the simplified product, verbatim.
        $unit = "CASE
                WHEN {$e}.weight IS NULL THEN {$e}.menu_item_price
                ELSE {$e}.menu_item_price * ({$e}.weight::double precision / 1000::double precision)
            END";

        $extras = "COALESCE((
                SELECT sum({$x}.price) FROM order_entry_extras {$x} WHERE {$x}.order_entry_id = {$e}.id
            ), 0::double precision)";

        return "(({$unit}) + {$extras})";
    }

    /**
     * `frontend/src/admin/lib/text.js`'s `normalize()` in SQL, for grouping free text the staff typed.
     *
     * The front end folds a search term with `String(t).normalize('NFD').replace(/[̀-ͯ]/g, '')
     * .toLowerCase().replace(/ς/g, 'σ').trim()`, and the cancellation reasons are free text keyed in at the
     * till: 3,003 rows, 1,231 distinct spellings. Folding on case and whitespace alone leaves 1,110 of them,
     * which is not a fold at all -- because the two things that actually vary are the **accent** and the
     * **final sigma**, and both are typed inconsistently by the same people on the same day. Measured
     * 2026-10-27: `ακυρο` is 176 rows across `ακυρο` and `άκυρο`, `λαθοσ τραπεζι` 149 across three spellings,
     * and `αλλο τραπεζι` -- 55 rows -- only reaches the reasons panel at all once its three spellings are one
     * group. So the fold has to be the same fold the rest of the back office uses, and it has to live in one
     * place or the two will drift the first time either side is touched.
     *
     * `unaccent` is not installed on this database, so the decomposition is a `translate()`: `lower()` first
     * (it handles the accented capitals of both alphabets, `lower('Ά')` = `'ά'` and `lower('Ö')` = `'ö'`, and
     * `Σ` -> `σ`), then every accented Greek lower-case vowel and Latin-1 letter to its bare letter, the final
     * sigma to the medial one, and the Greek combining marks to nothing at all -- `translate()` deletes a
     * character whose replacement is missing, so text that arrives already decomposed folds the same way. No
     * row in the data is decomposed today, measured.
     *
     * **Checked, not hoped:** over all 3,003 cancellation reasons this expression returns exactly what a PHP
     * transcription of `normalize()` returns, row for row. It takes the 1,231 distinct spellings to **968**,
     * where folding on case and whitespace alone leaves 1,110.
     *
     * Two deliberate limits, neither reachable by this data: the exotic two thirds of the `U+0300-U+036F` range
     * are not enumerated, which would need `unaccent` or an ICU collation; and the whitespace stripped is the
     * ASCII set PHP's `trim()` strips, where JavaScript's `.trim()` also strips the Unicode spaces (`U+00A0`
     * and friends). A letter with no decomposition at all (`ø`, `æ`, `ß`) is left alone, as `text.js` leaves it.
     */
    public static function folded(string $expression): string
    {
        // `btrim()` with no second argument strips spaces and nothing else; PHP's `trim()` and JavaScript's
        // `.trim()` strip the whole ASCII whitespace set, so the set is named rather than defaulted. No reason
        // in the data has a tab or a newline at either end, which is why this was invisible either way.
        return "btrim(translate(lower({$expression}), '" . self::FOLD_FROM . "', '" . self::FOLD_TO . "'),"
            . " E' \\t\\n\\r\\x0B')";
    }

    /** Whether anything at all was cancelled from an `order_entries` row, for a caller that only wants those. */
    public static function hasCancellations(string $entryAlias = 'e'): string
    {
        $e = self::alias($entryAlias);
        $c = self::CANCELLATIONS_ALIAS;

        return "EXISTS (SELECT 1 FROM order_entry_cancellations {$c} WHERE {$c}.order_entry_id = {$e}.id)";
    }

    /**
     * PHP's `round($x, 1)` over a `double precision` expression: through the double's own shortest decimal,
     * which is the number PHP rounds, and back to a double so the result keeps composing as a float.
     */
    private static function roundToTenCents(string $expression): string
    {
        return "round((({$expression})::double precision)::text::numeric, 1)::double precision";
    }

    /**
     * Aliases are interpolated into SQL, so they are checked rather than trusted: the shape, and then against
     * the names this class uses for its own subqueries.
     *
     * A caller's alias that collides with one of those is the dangerous case, because it does not fail -- it
     * produces money that is quietly wrong. `orderTotal('report_entry')` would emit
     * `WHERE report_entry.order_id = report_entry.id` and `lineTotal('report_extra')`
     * `WHERE report_extra.order_entry_id = report_extra.id`. Unquoted identifiers fold to lower case in
     * Postgres, so the comparison does too.
     *
     * Public because the expressions above are composed into larger statements whose own predicates name the
     * same tables: a caller that interpolates an alias of its own around them checks it here rather than
     * writing a second, weaker copy of this test (`ReportService` does).
     *
     * @throws InvalidArgumentException for an alias that is not a plain identifier, or that is one of this
     *         class's own
     */
    public static function alias(string $alias): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new InvalidArgumentException(sprintf('%s is not a usable table alias.', var_export($alias, true)));
        }

        if (in_array(strtolower($alias), [self::ENTRY_ALIAS, self::EXTRAS_ALIAS, self::CANCELLATIONS_ALIAS], true)) {
            throw new InvalidArgumentException(sprintf(
                '%s is reserved: ReportSql uses it for its own subqueries, and a caller using it too would '
                . 'produce a correlated join to itself rather than an error.',
                var_export($alias, true)
            ));
        }

        return $alias;
    }
}
