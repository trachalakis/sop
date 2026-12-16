<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Entities\Printer;
use Domain\Entities\VatRate;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\ApcuCache;
use Domain\Services\DefaultLanguage;

/** Lookups and the flush+cache-clear step shared by the menu API actions. */
final class MenuApiSupport
{
    public function __construct(
        private LanguagesRepository $languages,
        private PrintersRepository $printers,
        private DefaultLanguage $defaultLanguage,
        private EntityManager $em,
        private ApcuCache $cache
    ) {
    }

    /** @return Language[] active languages, the default first then by position */
    public function languages(): array
    {
        $all = $this->languages->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']);
        // Resolved once: DefaultLanguage is deliberately unmemoised, so asking it inside the comparator
        // would be a query per comparison.
        $defaultId = $this->defaultId();
        usort($all, fn(Language $a, Language $b) => [$a->getId() === $defaultId ? 0 : 1, $a->getPosition(), $a->getId()]
            <=> [$b->getId() === $defaultId ? 0 : 1, $b->getPosition(), $b->getId()]);
        return $all;
    }

    /**
     * The active languages as `id => locale`: the keys are the only language keys a translations body may carry,
     * and the locale is what an error message names. A language is its row, so neither is the two-letter code.
     *
     * @return array<int, string>
     */
    public function localesById(): array
    {
        $out = [];
        foreach ($this->languages() as $language) {
            $out[$language->getId()] = $language->getLocale();
        }
        return $out;
    }

    /** The id of the language whose name is mandatory, or null on an empty languages table. */
    public function defaultId(): ?int
    {
        return $this->defaultLanguage->language()?->getId();
    }

    /**
     * @return Printer[] active, by name
     *
     * Utility printers are in: `is_utility_printer` says which device the shopping list prints on, not whether a
     * menu item may route there, and 285 live items route to the utility printer `Pass`. Excluding them made every
     * save of those items return 422 `Άγνωστος εκτυπωτής` (spec 2026-10-30-printers-page-design 1.6).
     *
     * Inactive ones are out, and that is a different question from `printersFor()`'s: this is the list a drawer
     * offers as a NEW choice, and a parked printer is not one -- the top-level GraphQL `printers` query the waiter
     * apps read filters `isActive` (`AdminQueryType.php:71`), so an order ticket would never reach it. What is
     * already stored on an item survives a save because `printersFor()` accepts it, not because it is offered here.
     */
    public function activePrinters(): array
    {
        return $this->printers->findBy(['isActive' => true], ['name' => 'asc']);
    }

    /**
     * @param int[] $ids
     * @return Printer[]|null null when any id is not a printer at all
     *
     * **Every printer, parked ones included** -- this is the WRITE set, not the chip list, and the two answer
     * different questions. `activePrinters()` decides what a drawer may offer as a NEW choice; this decides what an
     * id already stored on the item is allowed to be. The item drawer resends `printerIds` verbatim on every save
     * (`menus.js` `itemDraft()`/`itemInput()`), and those ids come from the item's own `menu_items_printers` rows,
     * so filtering `isActive` here made parking a printer turn every item routed to it into a 422 `Άγνωστος
     * εκτυπωτής` -- 572 items for `Bar`, 286 for `Pass` -- naming an id the drawer no longer shows a chip for.
     * That is spec 1.6's defect in the other dimension, created by
     * the Active toggle spec 1.2 adds, and the anti-goal of 0.3 word for word.
     *
     * A route to a parked printer is the owner's own existing data, and accepting it back is not the same thing as
     * offering it: the id is already stored on the item, and the drawer resends it untouched.
     */
    public function printersFor(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        $found = $this->printers->findBy(['id' => $ids]);
        return count($found) === count($ids) ? array_values($found) : null;
    }

    /**
     * The VAT rates an item can be given, as the Menus page lists them: `[{id, name, rate}]` in the owner's order
     * (they are defined on the Settings page).
     *
     * @return list<array{id: int, name: string, rate: float}>
     */
    public function vatRates(): array
    {
        return array_map(
            static fn(VatRate $r): array => ['id' => $r->getId(), 'name' => $r->getName(), 'rate' => $r->getRate()],
            $this->em->getRepository(VatRate::class)->findBy([], ['position' => 'ASC', 'id' => 'ASC'])
        );
    }

    /** The stored rate with this id, or null. */
    public function vatRateFor(int $id): ?VatRate
    {
        return $id > 0 && $id <= 2147483647 ? $this->em->getRepository(VatRate::class)->find($id) : null;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    /**
     * The flush every menu write ends with, routing included - a printer list on an item or a section is part of
     * the menu, and the floor reads it through the cached GraphQL queries. The cache clear belongs with the commit,
     * after it and never before, or a reader in the window between them refills the cache from uncommitted state
     * and the floor keeps the old routing for up to 12 hours. ApcuCache is a collaborator rather than a bare call
     * so a test can prove this reaches it.
     */
    public function flush(): void
    {
        $this->em->flush();
        $this->cache->clear();
    }
}
