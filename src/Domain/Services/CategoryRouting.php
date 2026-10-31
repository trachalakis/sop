<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManager;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;

/**
 * The one owner of category -> printer routing (spec 2026-10-30-printers-page-design 1.5).
 *
 * Printing routes per item, through `menu_items_printers`. The Menus drawer's category -> printer control writes a
 * different table, `menu_sections_printers`, which no print-time consumer reads - so today setting it changes
 * nothing that prints, and a second editor over the item table would give two back-office screens two answers to
 * "where does this category print?". Both screens call this service instead, and it writes both tables: the item
 * table because it is the only one that routes, and the section mirror so the drawer keeps showing the same answer
 * and MenuItem::getEffectivePrinters() - which a new item in the section inherits from - stays coherent.
 *
 * Because two screens share it, the service holds no opinion about which printers a screen shows: every write names
 * the set it governs, and routes outside that set are preserved. The matrix governs the active non-`bill` printers,
 * so a bill or inactive route survives it; the Menus drawer governs every active printer, so unchecking one there
 * removes it. Hard-coding "preserve bill and inactive" would have put the matrix's column policy inside the shared
 * owner, and would have left the drawer able to add a bill route but not to remove one.
 */
final class CategoryRouting
{
    public const STATE_ALL = 'all';
    public const STATE_SOME = 'some';
    public const STATE_NONE = 'none';
    public const STATE_EMPTY = 'empty';

    public function __construct(private EntityManager $em)
    {
    }

    /**
     * Route this category to exactly these printers, and report what it did.
     *
     * The write set is the section's **non-archived** items - inactive ones included, because an inactive item can
     * be reactivated and should keep its routing - plus the section mirror.
     *
     * **It does not flush, and the caller owns both the flush and the cache clear.** Flushing here committed the
     * routing while the rest of the caller's request - translations, option groups - was still pending, so a later
     * failure (duplicate translation pairs are a live shape: see migrations/dedupe_menu_item_translations.php) left
     * routing written and APCu cleared with everything else lost. Call MenuApiSupport::flush(), which flushes and
     * then clears APCu through ApcuCache: without that clear a routing change takes up to 12 hours to reach the
     * floor, because every waiter app reads /admin/graph-ql?useCachedResults=true with a 43,200-second TTL.
     *
     * **It governs only what the caller says it governs, and preserves the rest.** The new set on each item is
     * $printers plus every printer already on that item that is **not in $governed**. A plain replace would
     * silently drop the one live route to `Receipts` and every route to an inactive printer the moment the owner
     * touched that item's section from the matrix, whose columns are the active non-`bill` printers: "left alone"
     * has to mean preserved on write, not merely absent from the columns. But the rule cannot be "preserve bill and
     * inactive" either, because the Menus drawer lists bill printers and must be able to remove one - an editor
     * that applies half of a click is worse than one that applies none, since the owner believes it took.
     *
     * The section mirror gets $printers exactly, with no preservation: its one consumer is
     * MenuItem::getEffectivePrinters() for an item with no printers of its own, which in practice is a **new** item
     * created in this section later, and that item should inherit the answer this write gave rather than a
     * neighbour's preserved leftovers.
     *
     * A caller that builds $governed from a role must read it through Printer::getRole(), never from the `role`
     * column: normalisation happens on write, so a row written before Printer::setRole() existed can still hold a
     * raw value that disagrees with `is_receipt_printer`. The entity is authoritative; the column is not.
     *
     * @param Printer[] $printers this category's new routing, within the governed set
     * @param Printer[] $governed every printer this caller decides for - the matrix's columns, or the drawer's list.
     *                            A route to a printer outside it is left exactly as it was.
     * @return array{items: int, archivedSkipped: int}
     */
    public function setForSection(MenuSection $section, array $printers, array $governed): array
    {
        $wanted = self::byId($printers);
        $decidedHere = self::byId($governed);
        $writable = self::writableItems($section);
        $archivedSkipped = count($section->getMenuItems()) - count($writable);

        foreach ($writable as $item) {
            $item->setPrinters(new ArrayCollection(array_values($wanted + self::ungoverned($item, $decidedHere))));
        }
        $section->setPrinters(new ArrayCollection(array_values($wanted)));

        return ['items' => count($writable), 'archivedSkipped' => $archivedSkipped];
    }

    /**
     * How this cell reads: `all`, `some` or `none` of the section's non-archived items route to this printer, or
     * `empty` when it has none.
     *
     * `empty` is its own state and not a vacuous `all`: 6 of the 72 live sections have no items, and a cell that
     * claimed `all` there would be a lie whose click wrote nothing. `some` is real too - 9 of the 144 live cells
     * are partial - so a caller that collapsed this to a checkbox would rewrite the owner's data on first click.
     *
     * @return self::STATE_*
     */
    public function stateFor(MenuSection $section, Printer $printer): string
    {
        return self::stateOf($section, $printer);
    }

    /**
     * stateFor() as a function of the loaded graph, for a serializer that has no service to inject: the read side of
     * routing needs no EntityManager, and the point of the single owner is that this code exists once, not that it
     * is reached through an instance. The write side and the inverse lookup stay instance methods, because they do
     * need one.
     *
     * @return self::STATE_*
     */
    public static function stateOf(MenuSection $section, Printer $printer): string
    {
        $writable = self::writableItems($section);
        if ($writable === []) {
            return self::STATE_EMPTY;
        }

        $routed = 0;
        foreach ($writable as $item) {
            if (self::routes($item, $printer)) {
                $routed++;
            }
        }

        return self::stateFrom($routed, count($writable));
    }

    /**
     * Every cell of a sections x printers grid, in one pass per section.
     *
     * The matrix is 144 live cells, and stateOf() re-filters the section's items on every call: asked cell by cell,
     * the live `Pass` category's 285 items would be walked once per column. This counts each section's items once
     * and increments a counter per printer, so the cost is the grid's items rather than its cells, and the
     * three-way comparison stays in the one place stateOf() also reads it from.
     *
     * The caller still owns the loading: pass sections whose items and item printers are already hydrated
     * (MenuSectionsRepository::routingRowsFor) or this will lazy-load a collection per item.
     *
     * @param MenuSection[] $sections
     * @param Printer[] $printers
     * @return array<int, array<int, string>> self::STATE_*, keyed by section id and then printer id
     */
    public static function statesOf(array $sections, array $printers): array
    {
        $zeroed = [];
        foreach ($printers as $printer) {
            $zeroed[$printer->getId()] = 0;
        }

        $grid = [];
        foreach ($sections as $section) {
            $writable = self::writableItems($section);
            $routed = $zeroed;
            foreach ($writable as $item) {
                // Collected per item first, so a printer that somehow appeared twice on one item counts once: a
                // count past the item total would read `some` on a fully routed category.
                $on = [];
                foreach ($item->getPrinters() as $printer) {
                    $on[$printer->getId()] = true;
                }
                foreach (array_keys($on) as $id) {
                    if (isset($routed[$id])) {
                        $routed[$id]++;
                    }
                }
            }

            $cells = [];
            foreach ($routed as $id => $count) {
                $cells[$id] = self::stateFrom($count, count($writable));
            }
            $grid[$section->getId()] = $cells;
        }

        return $grid;
    }

    /**
     * The three-way comparison every cell is read through, and the `empty` that is not a vacuous `all`.
     *
     * @return self::STATE_*
     */
    private static function stateFrom(int $routed, int $writable): string
    {
        if ($writable === 0) {
            return self::STATE_EMPTY;
        }
        if ($routed === 0) {
            return self::STATE_NONE;
        }

        return $routed === $writable ? self::STATE_ALL : self::STATE_SOME;
    }

    /**
     * How many items a write to this category would touch, which is the test for whether it may be written at all.
     *
     * A category with none is refused rather than written (409): the only consumer of the `menu_sections_printers`
     * mirror such a write would set is `MenuItemType::effectivePrinters`, a GraphQL field no client reads, so a
     * success would tell the owner a category was routed when nothing will ever print from it. 12 of the 144 live
     * cells are in this state, and the matrix draws them as text for the same reason.
     */
    public static function writableCount(MenuSection $section): int
    {
        return count(self::writableItems($section));
    }

    /**
     * The printers this category actually routes to, by name - read from the item table, the one that routes, so it
     * answers for data written long before this service existed, when the section mirror was left empty. A printer
     * on even one non-archived item is in the list; `bill` and inactive printers are too, because they are routes.
     *
     * @return Printer[]
     */
    public function printersForSection(MenuSection $section): array
    {
        return self::routesOf($section);
    }

    /** printersForSection() as a function of the loaded graph; see stateOf(). @return Printer[] */
    public static function routesOf(MenuSection $section): array
    {
        $printers = [];
        foreach (self::writableItems($section) as $item) {
            foreach ($item->getPrinters() as $printer) {
                $printers[$printer->getId()] = $printer;
            }
        }
        usort($printers, fn (Printer $a, Printer $b) => [$a->getName(), $a->getId()] <=> [$b->getName(), $b->getId()]);

        return array_values($printers);
    }

    /**
     * The inverse: the categories routed to this printer, for a printer card's route list. Derived from the same
     * table as everything else here, so the two directions cannot disagree; a partially routed category counts,
     * and an archived item never puts its category on a printer.
     *
     * @return MenuSection[]
     */
    public function sectionsForPrinter(Printer $printer): array
    {
        // DISTINCT narrows the rows the database sends for a section with several routed items; it is not what
        // makes the result unique, since Doctrine's object hydrator dedupes root entities on its own - so no test
        // can pin it, and none claims to.
        return $this->em->createQuery(
            'SELECT DISTINCT ms FROM ' . MenuSection::class . ' ms
               JOIN ms.menuItems mi
               JOIN mi.printers p
              WHERE p = :printer AND mi.isArchived = false
              ORDER BY ms.position ASC, ms.id ASC'
        )->setParameter('printer', $printer)->getResult();
    }

    /**
     * The items a write governs and a cell counts: the section's non-archived items. `isArchived` and `isActive`
     * are different columns and this is the archived one - the live `Pass` section has 285 items, 20 archived and
     * 46 merely inactive, and only the 20 are out.
     *
     * Read through the mapped collection rather than a query of its own: MenuSection::getMenuItems() is the
     * OneToMany Doctrine already maps, as getActiveMenuItems() filters over.
     *
     * @return MenuItem[]
     */
    private static function writableItems(MenuSection $section): array
    {
        return array_values($section->getMenuItems()->filter(fn (MenuItem $item) => !$item->getIsArchived())->toArray());
    }

    /**
     * The printers on this item that this caller does not decide for, so they survive the write. Which printers
     * those are is the caller's policy, not this service's: for the matrix they are the bill and inactive ones it
     * does not show, for the Menus drawer only the inactive ones.
     *
     * @param array<int, Printer> $governed keyed by id
     * @return array<int, Printer> keyed by id
     */
    private static function ungoverned(MenuItem $item, array $governed): array
    {
        $keep = [];
        foreach ($item->getPrinters() as $printer) {
            if (!array_key_exists($printer->getId(), $governed)) {
                $keep[$printer->getId()] = $printer;
            }
        }

        return $keep;
    }

    private static function routes(MenuItem $item, Printer $printer): bool
    {
        foreach ($item->getPrinters() as $on) {
            if ($on->getId() === $printer->getId()) {
                return true;
            }
        }

        return false;
    }

    /** @param Printer[] $printers @return array<int, Printer> keyed by id, so a repeated printer is one route */
    private static function byId(array $printers): array
    {
        $out = [];
        foreach ($printers as $printer) {
            $out[$printer->getId()] = $printer;
        }

        return $out;
    }
}
