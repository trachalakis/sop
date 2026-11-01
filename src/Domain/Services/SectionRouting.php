<?php

declare(strict_types=1);

namespace Domain\Services;

use Doctrine\ORM\EntityManager;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;

/**
 * What prints where, read from the menu: which categories a printer serves, and which printers a category's items
 * route to (spec 2026-11-01-routing-moves-to-menu-admin-design 1.2).
 *
 * **Read-only, and it has no write half on purpose.** Routing is edited in menu administration, as two plain lists:
 * an item's own printers (`menu_items_printers`) and its section's (`menu_sections_printers`). **An item with no
 * printers of its own inherits its section's** - `MenuItem::getEffectivePrinters()` is that rule, and this class's
 * one query has to agree with it. Nothing here writes a list through to the other one, so there is no governed set,
 * no preservation rule and no "partial" write to reason about.
 *
 * Because the section's list is a default and not a mirror, a printer can serve a category through its section
 * alone: the section names it and every item in it names nothing. sectionsForPrinter() reports that category. Read
 * from the item table only, as it was before this rule existed, it would say the printer serves nothing while the
 * floor prints on it.
 */
final class SectionRouting
{
    public const STATE_ALL = 'all';
    public const STATE_SOME = 'some';
    public const STATE_NONE = 'none';
    public const STATE_EMPTY = 'empty';

    public function __construct(private EntityManager $em)
    {
    }

    /**
     * How a category stands towards one printer, from its items' **own** lists: `all`, `some` or `none` of the
     * non-archived items name it, or `empty` when the category has no non-archived items.
     *
     * `empty` is its own state and not a vacuous `all`: a category with nothing to print has no answer to give.
     * `some` is real too - 9 of the 144 live printer/category pairs were partial - so a caller that collapsed this
     * to a boolean would misreport them. A static function of the loaded graph, because the serializer that reads
     * it has no service to inject and the rule needs no EntityManager.
     *
     * @return self::STATE_*
     */
    public static function stateOf(MenuSection $section, Printer $printer): string
    {
        $live = self::liveItems($section);
        if ($live === []) {
            return self::STATE_EMPTY;
        }

        $routed = 0;
        foreach ($live as $item) {
            if (self::routes($item, $printer)) {
                $routed++;
            }
        }
        if ($routed === 0) {
            return self::STATE_NONE;
        }

        return $routed === count($live) ? self::STATE_ALL : self::STATE_SOME;
    }

    /**
     * The printers this category's items name **themselves**, by name: the union of the non-archived items' own
     * lists, so a printer on even one item is in it. It answers for what is written on the items and does not apply
     * the inheritance rule: a category whose items all inherit reports none here, and its own list is the section's
     * to publish. Bill and inactive printers are included, because they are routes.
     *
     * @return Printer[]
     */
    public static function routesOf(MenuSection $section): array
    {
        $printers = [];
        foreach (self::liveItems($section) as $item) {
            foreach ($item->getPrinters() as $printer) {
                $printers[$printer->getId()] = $printer;
            }
        }
        usort($printers, fn (Printer $a, Printer $b) => [$a->getName(), $a->getId()] <=> [$b->getName(), $b->getId()]);

        return array_values($printers);
    }

    /**
     * The inverse: the categories this printer serves, for a printer card's route list and the delete dialog's
     * "these categories print here" warning. A category is served when a non-archived item in it **names** the
     * printer, or when the section names it and that item names no printer of its own and so inherits it - the same
     * answer `MenuItem::getEffectivePrinters()` gives per item.
     *
     * **Two things it deliberately does not report**, and neither is an oversight:
     * - An item with printers of its own does not inherit, so a section's printer is not credited for it. If every
     *   item in the section names its own, the section's printer serves nothing there and the section is absent.
     * - A section that names the printer but holds no non-archived item is absent, because there is nothing in it
     *   to print: it belongs in neither the card's list nor a warning that deleting the printer strands something.
     *   This is the rule archived items already follow, and the reason `STATE_EMPTY` exists. `JOIN ms.menuItems` is
     *   an inner join to say so; the archived predicate would also reject the NULL row a LEFT JOIN produced, so the
     *   two agree, and the join is what states the intent.
     *
     * The printer join is a LEFT join, because the inheriting branch is exactly the population that has no rows in
     * `menu_items_printers`: an inner join would remove them before the WHERE was read, and the branch could never
     * match. The archived filter sits **outside** both branches, so it applies to each. `menu_items_printers` has no
     * foreign key on either column, and the query is immune to both kinds of dangling row. A row whose
     * `menu_item_id` points at no item (5 exist live) cannot reach it, since it starts from `menu_items`. A row
     * whose `station_id` points at no printer is not an item's own printer - `getEffectivePrinters()` never sees
     * it, because hydrating the collection joins `printers` - so "has none of its own" is asked as `NOT EXISTS` over
     * `printers`, which resolves the row, and not as `SIZE(mi.printers) = 0`, which counts join-table rows alone
     * and would call such an item "has its own" while the floor prints its section's list.
     *
     * @return MenuSection[]
     */
    public function sectionsForPrinter(Printer $printer): array
    {
        // DISTINCT narrows the rows the database sends for a section with several matching items; it is not what
        // makes the result unique, since Doctrine's object hydrator dedupes root entities on its own - so no test
        // can pin it, and none claims to.
        return $this->em->createQuery(
            'SELECT DISTINCT ms FROM ' . MenuSection::class . ' ms
               JOIN ms.menuItems mi
               LEFT JOIN mi.printers p
              WHERE (p = :printer OR (:printer MEMBER OF ms.printers
                                      AND NOT EXISTS (SELECT 1 FROM ' . Printer::class . ' px WHERE px MEMBER OF mi.printers)))
                AND mi.isArchived = false
              ORDER BY ms.position ASC, ms.id ASC'
        )->setParameter('printer', $printer)->getResult();
    }

    /**
     * The section's non-archived items. `isArchived` and `isActive` are different columns and this is the archived
     * one - the live `Pass` section has 285 items, 20 archived and 46 merely inactive, and only the 20 are out:
     * an inactive item can be reactivated and keeps its routing.
     *
     * Read through the mapped collection rather than a query of its own: MenuSection::getMenuItems() is the
     * OneToMany Doctrine already maps, as getActiveMenuItems() filters over.
     *
     * @return MenuItem[]
     */
    private static function liveItems(MenuSection $section): array
    {
        return array_values($section->getMenuItems()->filter(fn (MenuItem $item) => !$item->getIsArchived())->toArray());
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
}
