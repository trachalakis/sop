<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\RouteId;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Entities\Printer;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Services\ApcuCache;
use Domain\Services\CategoryRouting;
use Domain\Services\DefaultLanguage;

/** Lookups, the clock and the flush+cache-clear step shared by the printers API actions. */
final class PrinterApiSupport
{
    /**
     * The zone every instant on this page is built in. Nothing in this application sets PHP's default timezone, so
     * a bare `new DateTimeImmutable()` would judge health and spell "last seen" in whatever the host's php.ini
     * says (CLAUDE.md).
     */
    public const TIMEZONE = 'Europe/Athens';

    public function __construct(
        private PrintersRepository $printers,
        private PrintJobsRepository $jobs,
        private CategoryRouting $routing,
        private DefaultLanguage $defaultLanguage,
        private EntityManager $em,
        private ApcuCache $cache
    ) {
    }

    public function printers(): PrintersRepository
    {
        return $this->printers;
    }

    public function jobs(): PrintJobsRepository
    {
        return $this->jobs;
    }

    /** The one owner of category -> printer routing, which the Menus page shares. */
    public function routing(): CategoryRouting
    {
        return $this->routing;
    }

    /** @return Printer[] every printer, active or not, by name: the page lists them all and parks rather than hides. */
    public function allByName(): array
    {
        return $this->printers->findBy([], ['name' => 'asc']);
    }

    /** The language a category is named in, or null on an empty languages table. */
    public function defaultLanguage(): ?Language
    {
        return $this->defaultLanguage->language();
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));
    }

    /**
     * The printer with this id, or null when there is none (the caller answers 404).
     *
     * It takes the route placeholder as the string it arrives as, and resolves it through `RouteId`: every id
     * column here is `int4`, and binding a digit string past 2147483647 makes PostgreSQL raise 22003 -- a 500 on
     * what is only ever a stale link.
     */
    public function printerOr404(string $id): ?Printer
    {
        $resolved = RouteId::from($id);

        return $resolved === null ? null : $this->printers->find($resolved);
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    /**
     * The flush every printer and routing write ends with: commit, and THEN clear APCu.
     *
     * Every waiter app reads the floor's printers and routes through `/admin/graph-ql?useCachedResults=true`, which
     * caches for 43,200 seconds, so a write that does not clear the store takes up to 12 hours to reach the floor
     * -- the single most likely silent omission in this sub-project (spec 1.8). The order is load-bearing the other
     * way too: a reader in the window between a clear and its commit refills the cache from state the commit has
     * not made true yet, and the floor keeps the old answer for those 12 hours anyway. `CategoryRouting`
     * deliberately does not flush, so a routing write reaches the database through here.
     *
     * ApcuCache is a collaborator rather than a bare `apcu_clear_cache()` so a test can prove this reaches it:
     * `apc.enable_cli` is 0 under PHPUnit, so the clear itself leaves nothing to observe.
     */
    public function flush(): void
    {
        $this->em->flush();
        $this->cache->clear();
    }
}
