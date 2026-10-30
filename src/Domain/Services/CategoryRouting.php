<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManager;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;

/**
 * The one owner of category -> printer routing (spec 2026-10-30-printers-page-design 1.5).
 *
 * Printing routes per item, through `menu_items_printers`. The Menus drawer's category -> printer control writes a
 * different table, `menu_sections_printers`, which no print-time consumer reads - so today setting it changes
 * nothing that prints, and a second editor over the item table would give two back-office screens two answers to
 * "where does this category print?". Both screens call this service instead, and it writes both tables: the item
 * table because it is the only one that routes, and the section mirror so the drawer keeps showing the same answer
 * and MenuItem::getEffectivePrinters() - which a new item in the section inherits from - stays coherent.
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
     * be reactivated and should keep its routing - plus the section mirror. One flush, so Doctrine writes both
     * tables in one transaction or neither.
     *
     * **It governs only the printers the matrix shows, and preserves the rest.** The matrix's columns are the
     * active non-`bill` printers, so a plain replace would silently drop the one live route to `Receipts` and every
     * route to an inactive printer the moment the owner touched that item's section: "left alone" has to mean
     * preserved on write, not merely absent from the columns. The new set is therefore $printers plus any printer
     * already on that item that is `bill` or inactive. The section mirror gets $printers exactly, so that a new
     * item created in the section inherits the answer the matrix gave and not a neighbour's preserved leftovers.
     *
     * A role is read through Printer::getRole(), never from the `role` column: normalisation happens on write, so a
     * row written before Printer::setRole() existed can still hold a raw value that disagrees with
     * `is_receipt_printer`. The entity is authoritative; the column is not.
     *
     * @param Printer[] $printers the printers the caller governs, i.e. the matrix's selection for this category
     * @return array{items: int, archivedSkipped: int}
     */
    public function setForSection(MenuSection $section, array $printers): array
    {
        $governed = $this->byId($printers);
        $writable = $this->writableItems($section);
        $archivedSkipped = count($section->getMenuItems()) - count($writable);

        foreach ($writable as $item) {
            $item->setPrinters(new ArrayCollection(array_values($governed + $this->ungoverned($item))));
        }
        $section->setPrinters(new ArrayCollection(array_values($governed)));

        $this->em->flush();

        // Every waiter app reads /admin/graph-ql?useCachedResults=true, cached for 43,200 seconds, so without this
        // a routing change takes up to 12 hours to reach the floor. Follows MenuApiSupport::flush().
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }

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
        $writable = $this->writableItems($section);
        if ($writable === []) {
            return self::STATE_EMPTY;
        }

        $routed = 0;
        foreach ($writable as $item) {
            if ($this->routes($item, $printer)) {
                $routed++;
            }
        }

        if ($routed === 0) {
            return self::STATE_NONE;
        }

        return $routed === count($writable) ? self::STATE_ALL : self::STATE_SOME;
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
        $printers = [];
        foreach ($this->writableItems($section) as $item) {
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
    private function writableItems(MenuSection $section): array
    {
        return array_values($section->getMenuItems()->filter(fn (MenuItem $item) => !$item->getIsArchived())->toArray());
    }

    /**
     * The printers on this item that the caller does not govern, so they survive the write: the `bill` ones and the
     * inactive ones, which are exactly the printers the matrix does not show.
     *
     * @return array<int, Printer> keyed by id
     */
    private function ungoverned(MenuItem $item): array
    {
        $keep = [];
        foreach ($item->getPrinters() as $printer) {
            if (!$printer->getIsActive() || $printer->getRole() === PrinterRole::bill) {
                $keep[$printer->getId()] = $printer;
            }
        }

        return $keep;
    }

    private function routes(MenuItem $item, Printer $printer): bool
    {
        foreach ($item->getPrinters() as $on) {
            if ($on->getId() === $printer->getId()) {
                return true;
            }
        }

        return false;
    }

    /** @param Printer[] $printers @return array<int, Printer> keyed by id, so a repeated printer is one route */
    private function byId(array $printers): array
    {
        $out = [];
        foreach ($printers as $printer) {
            $out[$printer->getId()] = $printer;
        }

        return $out;
    }
}
