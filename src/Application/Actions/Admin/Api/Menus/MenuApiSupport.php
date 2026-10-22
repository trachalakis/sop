<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Entities\Printer;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\DefaultLanguage;

/** Lookups and the flush+cache-clear step shared by the menu API actions. */
final class MenuApiSupport
{
    public function __construct(
        private LanguagesRepository $languages,
        private PrintersRepository $printers,
        private DefaultLanguage $defaultLanguage,
        private EntityManager $em
    ) {
    }

    /** @return Language[] active languages, default first then by id */
    public function languages(): array
    {
        $all = $this->languages->findBy(['isActive' => true], ['id' => 'asc']);
        usort($all, fn(Language $a, Language $b) => [$a->getIsoCode() === $this->defaultCode() ? 0 : 1, $a->getId()] <=> [$b->getIsoCode() === $this->defaultCode() ? 0 : 1, $b->getId()]);
        return $all;
    }

    /** @return string[] */
    public function codes(): array
    {
        return array_map(fn(Language $l) => $l->getIsoCode(), $this->languages());
    }

    public function defaultCode(): string
    {
        return $this->defaultLanguage->code();
    }

    /** @return Printer[] active, non-utility, by name */
    public function activePrinters(): array
    {
        return $this->printers->findBy(['isActive' => true, 'isUtilityPrinter' => false], ['name' => 'asc']);
    }

    /** @param int[] $ids @return Printer[]|null null when any id is not an active printer */
    public function printersFor(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        $found = $this->printers->findBy(['id' => $ids, 'isActive' => true, 'isUtilityPrinter' => false]);
        return count($found) === count($ids) ? array_values($found) : null;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    public function flush(): void
    {
        $this->em->flush();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
