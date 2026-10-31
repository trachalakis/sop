<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\ListPrinters;
use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Actions\Admin\Printers;
use Application\Serializers\PrinterSerializer;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\MenuSection;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Services\ApcuCache;
use Doctrine\Common\Collections\ArrayCollection;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\ApiTestCase;

/**
 * `GET /admin/api/printers`, the page action that embeds its payload, and the two shared pieces the later tasks
 * call: `PrinterApiSupport::flush()` and `::printerOr404()` (spec 2026-10-30-printers-page-design 1.2/1.8).
 *
 * Every printer and job this test reads it seeds itself, under `label-` names no real printer has: the install's
 * `printers`, `print_jobs` and `user_permissions` rows are the owner's live data, and the transaction
 * DatabaseTestCase opens around every test is rolled back.
 *
 * The fixtures deliberately do NOT mirror the live shape, and both departures are the point. All four live
 * printers read `neverSeen` (every health column is NULL), so a fixture copied from them could not tell the four
 * states apart; and all 37 live failures are months old, so none of them is retryable and a fixture copied from
 * them could not tell `failed` from `retryable`.
 *
 * `payload()` clears the EntityManager first, so every assertion is against entities hydrated from the database
 * exactly as a real request hydrates them -- which is what makes the published `lastSeenAt` a claim about a zone
 * round trip rather than about the object this test happens to hold.
 */
final class PrintersApiTest extends ApiTestCase
{
    private bool $hadKey;
    private mixed $originalKey;

    protected function setUp(): void
    {
        parent::setUp();

        // A developer's app/.env may carry a key, which would make `endpointKeyed` true in every test below.
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
    }

    protected function tearDown(): void
    {
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    /**
     * A printer of this install's shape, named `label-<8 hex>`.
     *
     * `$lead` is the first of those hex digits, so a test can pin an order without depending on how the database
     * collates the rest. `isReceiptPrinter` is set by reflection: setHasReceiptPrinter() assigns a dynamic
     * property, so no setter can initialise the typed one and a flush would throw on it.
     */
    private function printer(
        bool $active = true,
        bool $receipt = false,
        PrinterRole $role = PrinterRole::kitchen,
        ?string $lastPollAt = null,
        ?string $lastSeenAt = null,
        ?string $lastStatus = null,
        ?string $lastError = null,
        string $lead = '7',
    ): Printer {
        $printer = new Printer();
        $printer->setName('label-' . $lead . substr(bin2hex(random_bytes(4)), 0, 7));
        $printer->setIsActive($active);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        (new ReflectionProperty(Printer::class, 'isReceiptPrinter'))->setValue($printer, $receipt);
        $printer->setRole($role);
        $printer->setLastPollAt($lastPollAt === null ? null : $this->now($lastPollAt));
        $printer->setLastSeenAt($lastSeenAt === null ? null : $this->now($lastSeenAt));
        $printer->setLastStatus($lastStatus);
        $printer->setLastError($lastError);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function job(
        Printer $printer,
        PrintJobStatus $status,
        string $createdAt,
        ?string $failedAt = null,
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printer->getName());
        $job->setXml('<epos-print>' . bin2hex(random_bytes(3)) . '</epos-print>');
        $job->setCreatedAt($this->now($createdAt));
        if ($status === PrintJobStatus::failed) {
            $job->markFailed($this->now($failedAt ?? $createdAt));
        } else {
            $job->setStatus($status);
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    /** A section of its own menu, with one item routed to each of `$printers`. */
    private function section(string $name, array $printers = [], array $mirror = []): MenuSection
    {
        $menu = MenuEntitiesTest::makeMenu($this->em, bin2hex(random_bytes(3)));
        $section = MenuEntitiesTest::makeSection($this->em, $menu, $name, 1);
        $item = MenuEntitiesTest::makeItem($this->em, $section, $name . ' item', 5.0, 1);
        if ($printers !== []) {
            $item->setPrinters(new ArrayCollection($printers));
        }
        if ($mirror !== []) {
            $section->setPrinters(new ArrayCollection($mirror));
        }
        $this->em->flush();

        return $section;
    }

    /** The name this payload calls a category: the default language's, as the Menus page writes it. */
    private function sectionName(MenuSection $section): string
    {
        $translation = $section->getTranslationFor($this->defaultLanguage());
        $this->assertNotNull($translation, 'the fixture names the section in the default language');

        return $translation->getName();
    }

    // ---------------------------------------------------------------- the endpoint

    /** The whole payload, read through the action, over entities hydrated from the database. */
    private function payload(): array
    {
        $this->em->clear();
        $response = $this->call(ListPrinters::class, 'GET', '/admin/api/printers');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));

        return $this->json($response);
    }

    /** The printers of the payload, keyed by name. @return array<string, array> */
    private function rows(): array
    {
        return array_column($this->payload()['printers'], null, 'name');
    }

    private function row(Printer $printer): array
    {
        $rows = $this->rows();
        $this->assertArrayHasKey($printer->getName(), $rows, 'the printer is published');

        return $rows[$printer->getName()];
    }

    // ---------------------------------------------------------------- the four states

    public function test_the_four_health_states_are_published(): void
    {
        $seen = $this->printer(lastPollAt: '-10 seconds');
        $notSeen = $this->printer(lastSeenAt: '-1 hour');
        $neverSeen = $this->printer();
        // Contacted ten seconds ago AND inactive: `inactive` must come from the flag, not from silence, so the
        // four fixtures cannot coincide.
        $inactive = $this->printer(active: false, lastPollAt: '-10 seconds');

        $rows = $this->rows();

        $this->assertSame('seen', $rows[$seen->getName()]['health']);
        $this->assertSame('notSeen', $rows[$notSeen->getName()]['health']);
        $this->assertSame('neverSeen', $rows[$neverSeen->getName()]['health']);
        $this->assertSame('inactive', $rows[$inactive->getName()]['health'], 'the flag decides, not the last contact');
        $this->assertTrue($rows[$seen->getName()]['isActive']);
        $this->assertFalse($rows[$inactive->getName()]['isActive']);
    }

    /**
     * The point of the whole status column. A page that collapsed these two would tell the owner that all four of
     * this install's printers are "offline", which claims they were once online: every one of them is `neverSeen`.
     */
    public function test_never_seen_is_distinct_from_not_seen(): void
    {
        $neverSeen = $this->printer();
        $notSeen = $this->printer(lastSeenAt: '-1 hour');

        $rows = $this->rows();
        $never = $rows[$neverSeen->getName()];
        $not = $rows[$notSeen->getName()];

        $this->assertNotSame($never['health'], $not['health'], 'never contacted is not the same as gone quiet');
        $this->assertSame('neverSeen', $never['health']);
        $this->assertSame('notSeen', $not['health']);
        // And the fact under the judgement, in the zone the page shows it in.
        $this->assertNull($never['lastSeenAt'], 'a printer we have never heard from has no last contact');
        $this->assertSame($this->now('-1 hour')->format('Y-m-d H:i:s'), $not['lastSeenAt']);
    }

    /** The newer of the two contact columns, whichever it is: one definition of "last seen" (PrinterHealth). */
    public function test_last_seen_is_the_newer_of_the_poll_and_the_status_report(): void
    {
        $polledLast = $this->printer(lastPollAt: '-2 minutes', lastSeenAt: '-9 minutes');
        $reportedLast = $this->printer(lastPollAt: '-9 minutes', lastSeenAt: '-2 minutes');

        $rows = $this->rows();

        $this->assertSame($this->now('-2 minutes')->format('Y-m-d H:i:s'), $rows[$polledLast->getName()]['lastSeenAt']);
        $this->assertSame($this->now('-2 minutes')->format('Y-m-d H:i:s'), $rows[$reportedLast->getName()]['lastSeenAt']);
    }

    // ---------------------------------------------------------------- role

    public function test_a_bill_printer_publishes_its_role_as_bill(): void
    {
        $bill = $this->printer(receipt: true);
        $kitchen = $this->printer();
        $bar = $this->printer(role: PrinterRole::bar);

        $rows = $this->rows();

        $this->assertSame('bill', $rows[$bill->getName()]['role']);
        $this->assertSame('kitchen', $rows[$kitchen->getName()]['role']);
        $this->assertSame('bar', $rows[$bar->getName()]['role'], 'bar is its own label');
    }

    /**
     * Read through `Printer::getRole()`, never off the `role` column: normalisation happens on write, so a row
     * written before the column existed -- or by a legacy page that flipped the boolean -- can hold a raw value
     * that disagrees with `is_receipt_printer`. Both disagreeing pairs are forced here in SQL.
     */
    public function test_the_role_published_is_the_one_the_receipt_flag_backs_not_the_stored_column(): void
    {
        $receipt = $this->printer(receipt: true);
        $notReceipt = $this->printer();
        $this->em->getConnection()->executeStatement(
            'UPDATE printers SET role = :role WHERE id = :id',
            ['role' => 'kitchen', 'id' => $receipt->getId()]
        );
        $this->em->getConnection()->executeStatement(
            'UPDATE printers SET role = :role WHERE id = :id',
            ['role' => 'bill', 'id' => $notReceipt->getId()]
        );

        $rows = $this->rows();

        $this->assertSame('bill', $rows[$receipt->getName()]['role'], 'a receipt printer is bill whatever the column holds');
        $this->assertSame('kitchen', $rows[$notReceipt->getName()]['role'], 'a stored bill that no boolean backs is kitchen');
    }

    // ---------------------------------------------------------------- the queue

    /**
     * `Try again` is offered only for failures the queue can still serve, so the count the button rests on is not
     * the failure count. The live queue is 37 failures, all months old, so this fixture is the one shape the
     * install cannot show: a failure young enough to retry beside one that is not.
     */
    public function test_the_queue_counts_separate_retryable_from_stranded_failures(): void
    {
        $printer = $this->printer();
        $stale = $this->printer();
        $quiet = $this->printer();
        $pending = $this->job($printer, PrintJobStatus::pending, '-1 hour');
        $retryable = $this->job($printer, PrintJobStatus::failed, '-1 hour', failedAt: '-30 minutes');
        $stranded = $this->job($printer, PrintJobStatus::failed, '-10 days', failedAt: '-9 days');
        $this->job($printer, PrintJobStatus::completed, '-1 hour');
        // The install's own shape, which is the one a count must not flatter: every live failure is months old.
        $this->job($stale, PrintJobStatus::failed, '-5 months', failedAt: '-5 months');

        $rows = $this->rows();

        $this->assertSame(
            ['pending' => 1, 'failed' => 2, 'retryable' => 1],
            $rows[$printer->getName()]['queued'],
            'both failures are failures; only the young one can be retried'
        );
        // Three numbers that cannot be produced by the same expression as the printer above: a bound read the wrong
        // way round would answer 1 here, and a `retryable` that is really the failure count would answer 1 too.
        $this->assertSame(
            ['pending' => 0, 'failed' => 1, 'retryable' => 0],
            $rows[$stale->getName()]['queued'],
            'a months-old failure is a failure the Try again button must not offer'
        );
        $this->assertSame(
            ['pending' => 0, 'failed' => 0, 'retryable' => 0],
            $rows[$quiet->getName()]['queued'],
            'the counts are this printer\'s, not the queue\'s'
        );

        // The same question asked of the entity, which is what the retry endpoint will ask: one definition.
        $now = $this->now();
        $this->assertTrue($this->em->find(PrintJob::class, $retryable->getId())->isRetryable($now));
        $this->assertFalse($this->em->find(PrintJob::class, $stranded->getId())->isRetryable($now), 'too old for the queue');
        $this->assertFalse($this->em->find(PrintJob::class, $pending->getId())->isRetryable($now), 'a pending job is not a retry');
    }

    // ---------------------------------------------------------------- order

    public function test_the_list_is_ordered_by_name(): void
    {
        // Inserted last-first, so the natural row order is the wrong one: a list with no ordering fails here.
        $last = $this->printer(lead: 'f');
        $first = $this->printer(lead: '0');

        $names = array_column($this->payload()['printers'], 'name');

        $this->assertContains($first->getName(), $names);
        $this->assertLessThan(
            array_search($last->getName(), $names, true),
            array_search($first->getName(), $names, true),
            'label-0... comes before label-f...'
        );
        // And the whole list, including the install's own four, is the order the database gives.
        $this->assertSame(
            $this->em->getConnection()->fetchFirstColumn('SELECT name FROM printers ORDER BY name'),
            $names
        );
    }

    // ---------------------------------------------------------------- what it prints

    /**
     * The routes come from `menu_items_printers` through CategoryRouting -- the table that actually routes -- and
     * never from the `menu_sections_printers` mirror, which holds 0 rows of 72 sections on this install while the
     * item table holds 859. The second section below is mirrored and routes nothing, and must not be listed.
     */
    public function test_the_route_names_are_the_categories_whose_items_route_here(): void
    {
        $printer = $this->printer();
        $routed = $this->section('Ψητά ' . bin2hex(random_bytes(2)), printers: [$printer]);
        $mirroredOnly = $this->section('Καθρέφτης ' . bin2hex(random_bytes(2)), mirror: [$printer]);
        $elsewhere = $this->section('Αλλού ' . bin2hex(random_bytes(2)));

        $names = $this->row($printer)['routeNames'];

        $this->assertSame([$this->sectionName($routed)], $names);
        $this->assertNotContains($this->sectionName($mirroredOnly), $names, 'the mirror does not route');
        $this->assertNotContains($this->sectionName($elsewhere), $names);
    }

    /** A bill printer's Prints line is fixed copy, not a category list: `is_receipt_printer` genuinely backs it. */
    public function test_a_bill_printer_prints_bills_whatever_routes_to_it(): void
    {
        $bill = $this->printer(receipt: true);
        $routed = $this->section('Ψητά ' . bin2hex(random_bytes(2)), printers: [$bill]);

        $this->assertSame([PrinterSerializer::BILL_ROUTE_LABEL], $this->row($bill)['routeNames']);
        $this->assertNotContains($this->sectionName($routed), $this->row($bill)['routeNames']);
    }

    // ---------------------------------------------------------------- the payload itself

    public function test_each_printer_publishes_the_agreed_fields(): void
    {
        $printer = $this->printer(lastPollAt: '-10 seconds', lastStatus: 'WARNING', lastError: 'Paper low');

        $row = $this->row($printer);

        $this->assertSame([
            'id', 'name', 'role', 'health', 'lastSeenAt', 'lastStatus', 'lastError',
            'isActive', 'printerType', 'printerAddress', 'routeNames', 'queued',
        ], array_keys($row));
        $this->assertSame($printer->getId(), $row['id']);
        $this->assertSame('WARNING', $row['lastStatus']);
        $this->assertSame('Paper low', $row['lastError'], 'the device\'s own words, never a guess of ours');
        $this->assertSame('server_direct_print', $row['printerType']);
        $this->assertSame('10.0.0.1', $row['printerAddress']);
        $this->assertSame(['pending', 'failed', 'retryable'], array_keys($row['queued']));
    }

    /**
     * A key set on the server but missing from one device's two URLs makes that printer read dead for ever, and
     * nothing else on the page can tell that apart from a real outage. The page can only say so if it is told.
     */
    public function test_the_payload_says_whether_the_printer_endpoints_are_keyed(): void
    {
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->assertFalse($this->payload()['endpointKeyed'], 'unset');

        // app/.env.example ships PRINTER_ENDPOINT_KEY="", so present-but-empty is unguarded too.
        $_ENV['PRINTER_ENDPOINT_KEY'] = '';
        $this->assertFalse($this->payload()['endpointKeyed'], 'empty');

        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';
        $this->assertTrue($this->payload()['endpointKeyed'], 'set');
    }

    // ---------------------------------------------------------------- the page

    /** @return array{template: string, data: array} what the page asked Twig to render */
    private function pageView(): array
    {
        $captured = [];
        $twig = $this->createMock(Twig::class);
        $twig->expects($this->once())->method('render')->willReturnCallback(
            function (Response $response, string $template, array $data) use (&$captured): Response {
                $captured = ['template' => $template, 'data' => $data];

                return $response;
            }
        );

        $action = new Printers($twig, $this->container->get(ListPrinters::class));
        $response = $action((new ServerRequestFactory())->createServerRequest('GET', '/admin/printers'), new Response());

        $this->assertSame(200, $response->getStatusCode(), 'the page renders; nothing redirects (spec 1.8)');

        return $captured;
    }

    public function test_the_page_renders_the_vue_shell_with_the_endpoints_own_payload(): void
    {
        $this->printer(lastPollAt: '-10 seconds');

        $view = $this->pageView();

        $this->assertSame('admin/bo_skeleton.twig', $view['template'], 'the section needs no template of its own');
        $this->assertSame('printers', $view['data']['section']);
        $this->assertSame('Εκτυπωτές', $view['data']['pageTitle']);
        $this->assertSame('printers', $view['data']['activeNavLink']);
        // The first paint is the endpoint's own payload, so there is no second shape to disagree.
        $this->assertSame($this->payload(), $view['data']['props']);
    }

    /** The literal the page sends and the literal the sidebar compares it with, in one assertion. */
    public function test_the_sidebar_marks_printers_as_the_active_link(): void
    {
        $html = $this->container->get(Twig::class)->fetch('admin/partials/bo_shell.twig', [
            'siteName' => 'Test Site',
            'currentUser' => null,
            'menus' => [],
            'activeNavLink' => $this->pageView()['data']['activeNavLink'],
        ]);

        $this->assertMatchesRegularExpression('#href="/admin/printers"[^>]*aria-current="page"#', $html);
        $this->assertDoesNotMatchRegularExpression('#href="/admin/print-jobs"[^>]*aria-current="page"#', $html);
    }

    // ---------------------------------------------------------------- what tasks 5-7 call

    /**
     * The flush every printer write will end with. The cache clear belongs AFTER the commit: every waiter app
     * reads the floor's printers and routes through `/admin/graph-ql?useCachedResults=true` with a 43,200-second
     * TTL, and a reader in the window between a clear and its commit refills the cache from uncommitted state and
     * keeps the old answer for up to 12 hours.
     */
    public function test_the_shared_flush_commits_and_then_clears_the_graphql_cache(): void
    {
        $support = $this->container->get(PrinterApiSupport::class);
        $printer = $this->printer();
        $cache = $this->container->get(ApcuCache::class);
        $before = $cache->clears;

        $printer->setPrinterAddress('10.9.9.9');
        $support->flush();

        $this->assertSame($before + 1, $cache->clears, 'the APCu store is cleared');
        $this->assertSame(
            '10.9.9.9',
            $this->em->getConnection()->fetchOne('SELECT printer_address FROM printers WHERE id = ?', [$printer->getId()]),
            'and the change was written first'
        );
    }

    public function test_printer_or_404_resolves_an_id_and_refuses_anything_else(): void
    {
        $support = $this->container->get(PrinterApiSupport::class);
        $printer = $this->printer();

        $this->assertSame($printer->getId(), $support->printerOr404((string) $printer->getId())?->getId());
        foreach (['', '0', '-3', 'abc', '1.5', '9999999999', (string) $printer->getId() . 'x'] as $junk) {
            $this->assertNull($support->printerOr404($junk), 'junk id ' . var_export($junk, true));
        }
    }
}
