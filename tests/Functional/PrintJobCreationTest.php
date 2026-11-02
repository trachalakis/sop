<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Printers\TestPrinter;
use Application\Actions\Admin\CreatePrintJob;
use Application\Actions\PrinterStatus;
use Application\Actions\Sdp;
use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use Application\Services\LogThrottle;
use DateTimeImmutable;
use DateTimeZone;
use DI\Container;
use DI\ContainerBuilder;
use Doctrine\ORM\EntityManager;
use Domain\Entities\PrintJob;
use Domain\Entities\Printer;
use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Enums\PrinterType;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\PrintJobsRepository;
use Domain\Repositories\RolesRepository;
use Domain\Services\PrintJobCreator;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The three paths that create a print job -- `POST /print-jobs/create`, the Printers page's test print and the GraphQL
 * `createPrintJob` mutation -- all write `title` and `created_by` and prune (spec 2026-11-02-print-queue-page 1.3, 1.7).
 *
 * **Every claim is read back off the `print_jobs` row**, raw, never off the response the path chose to send.
 *
 * **A container of its own per test.** `created_by` comes from the 'SessionUser' entry, which PHP-DI resolves once and
 * caches, so the shared test container may already hold it from an earlier test; and the paths resolve their
 * collaborators from the container. A fresh one sharing this test's EntityManager sees the session this test sets and
 * the rows this test's transaction holds, and nothing it does leaks into another test.
 *
 * Everything is seeded here inside DatabaseTestCase's rolled-back transaction: printers as `label-<hex>`, users as
 * `@example.test`. The install's own jobs (37 failed, 1 pending) are never completed or cancelled, so no prune touches
 * them.
 */
final class PrintJobCreationTest extends DatabaseTestCase
{
    private bool $hadKey;
    private mixed $originalKey;
    private string $throttleDir;

    protected function setUp(): void
    {
        parent::setUp();
        // A developer's app/.env may carry a key, which would turn the device polls below into refusals.
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->throttleDir = sys_get_temp_dir() . '/sop-throttle-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }
        @unlink($this->throttleDir . '/printer-log-throttle.log');
        @rmdir($this->throttleDir);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function freshContainer(): Container
    {
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $container = $builder->build();
        $container->set(EntityManager::class, $this->em);

        return $container;
    }

    private function now(string $modify = 'now'): DateTimeImmutable
    {
        return new DateTimeImmutable($modify, new DateTimeZone('Europe/Athens'));
    }

    private function label(): string
    {
        return 'label-' . bin2hex(random_bytes(4));
    }

    private function printer(): Printer
    {
        $printer = new Printer();
        $printer->setName($this->label());
        $printer->setIsActive(true);
        $printer->setPrinterAddress('10.0.0.1');
        $printer->setPrinterType(PrinterType::SDP);
        $printer->setIsUtilityPrinter(false);
        $printer->setIsReceiptPrinter(false);
        $this->em->persist($printer);
        $this->em->flush();

        return $printer;
    }

    private function signIn(string $fullName = 'Test Waiter', array $roleNames = []): User
    {
        $roles = [];
        foreach ($roleNames as $name) {
            $role = $this->container->get(RolesRepository::class)->findOneBy(['name' => $name]);
            if ($role === null) {
                $role = new Role($name, $name);
                $this->em->persist($role);
            }
            $roles[] = $role;
        }
        $user = StaffEntitiesTest::makeUser($this->em, $fullName, 'creation-' . bin2hex(random_bytes(4)) . '@example.test', $roles);
        $_SESSION['user'] = $user;

        return $user;
    }

    /** A completed job `$daysAgo` days old whose last hand-out was then, i.e. one the prune ages from that day. */
    private function finishedJob(string $printerName, int $daysAgo): int
    {
        $job = new PrintJob();
        $job->setPrinter($printerName);
        $job->setXml('<epos-print>old</epos-print>');
        $job->setStatus(PrintJobStatus::completed);
        $job->setCreatedAt($this->now("-{$daysAgo} days"));
        $job->setAttempts(1);
        $job->setLastAttemptedAt($this->now("-{$daysAgo} days"));
        $this->em->persist($job);
        $this->em->flush();

        return $job->getId();
    }

    private function exists(int $id): bool
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM print_jobs WHERE id = ?', [$id]) === 1;
    }

    /** The one row a printer's name holds, raw. @return array<string, mixed> */
    private function rowFor(string $printerName): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, printer, xml, status, title, created_by FROM print_jobs WHERE printer = ?',
            [$printerName]
        );
        $this->assertCount(1, $rows, 'exactly one job under the printer name ' . $printerName);

        return $rows[0];
    }

    private function createViaPost(Container $container, array|string $body): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/print-jobs/create');
        $stream = $request->getBody();
        $stream->write(is_string($body) ? $body : json_encode($body));
        $stream->rewind();

        return $container->get(CreatePrintJob::class)($request, new Response());
    }

    private function testPrint(Container $container, Printer $printer, array $body): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/api/printers/' . $printer->getId() . '/test')
            ->withParsedBody($body);

        return $container->get(TestPrinter::class)($request, new Response(), ['id' => (string) $printer->getId()]);
    }

    private function schema(): Schema
    {
        return new Schema(['query' => new AdminQueryType(), 'mutation' => new MutationType()]);
    }

    /** @return array<string, mixed> */
    private function mutate(Container $container, string $document): array
    {
        return GraphQL::executeQuery($this->schema(), $document, null, $container)->toArray();
    }

    // ---------------------------------------------------------------- POST /print-jobs/create

    public function test_create_without_title_still_creates(): void
    {
        // Spec claim 7: a stale cached floor bundle posts exactly {printer, xml}.
        $printer = $this->printer();
        $container = $this->freshContainer();

        $response = $this->createViaPost($container, ['printer' => $printer->getName(), 'xml' => '<epos-print>stale</epos-print>']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
        $row = $this->rowFor($printer->getName());
        $this->assertSame('<epos-print>stale</epos-print>', $row['xml']);
        $this->assertSame('pending', $row['status']);
        $this->assertNull($row['title'], 'no title was sent, so none is stored');
        $this->assertNull($row['created_by'], 'nobody is signed in, so nobody is recorded');
    }

    public function test_create_stores_title_and_the_session_user(): void
    {
        $printer = $this->printer();
        $user = $this->signIn('Maria Papadopoulou');
        $container = $this->freshContainer();

        $this->createViaPost($container, [
            'printer' => $printer->getName(),
            'xml' => '<epos-print>x</epos-print>',
            'title' => 'Κουζίνα · Τραπέζι 7 · γύρος 2',
            // Everything a client might try to claim about who it is, under every plausible key.
            'created_by' => 'Mallory',
            'createdBy' => 'Mallory',
            'user' => 'Mallory',
        ]);

        $row = $this->rowFor($printer->getName());
        $this->assertSame('Κουζίνα · Τραπέζι 7 · γύρος 2', $row['title']);
        $this->assertSame($user->getFullName(), $row['created_by'], 'created_by is the session user, never the body');
    }

    public function test_the_title_is_cut_to_the_column_and_never_refuses_the_job(): void
    {
        // Multibyte on purpose: the column counts characters, and a byte cut would split a Greek letter in half.
        $printer = $this->printer();
        $container = $this->freshContainer();

        $this->createViaPost($container, ['printer' => $printer->getName(), 'xml' => '<epos-print>x</epos-print>', 'title' => str_repeat('ω', 300)]);

        $this->assertSame(str_repeat('ω', PrintJobCreator::TITLE_LENGTH), $this->rowFor($printer->getName())['title']);
    }

    public function test_a_title_the_column_cannot_hold_is_coerced_and_the_job_is_still_created(): void
    {
        // Non-strings are ignored; invalid UTF-8 and NUL bytes (which PostgreSQL refuses in a varchar) are cleaned;
        // a blank title is NULL. None of them may lose the bill.
        $cases = [
            'array' => [['a' => 1], null],
            'number' => [7, null],
            'bool' => [true, null],
            'null' => [null, null],
            'blank' => ["  \n ", null],
            'nul byte' => ["Bar\0junk", 'Barjunk'],
            'invalid utf8' => ["Bad \xC3\x28 bytes", null],
        ];
        $container = $this->freshContainer();
        foreach ($cases as $name => [$title, $expected]) {
            $printer = $this->printer();
            if ($name === 'invalid utf8') {
                // JSON cannot carry invalid UTF-8 (json_decode refuses the body), so this one reaches the creator directly.
                $container->get(PrintJobCreator::class)->create($printer->getName(), '<epos-print>x</epos-print>', $title, $this->now());
            } else {
                $response = $this->createViaPost($container, ['printer' => $printer->getName(), 'xml' => '<epos-print>x</epos-print>', 'title' => $title]);
                $this->assertSame(200, $response->getStatusCode(), $name);
            }
            $stored = $this->rowFor($printer->getName())['title'];
            if ($name === 'invalid utf8') {
                $this->assertIsString($stored);
                $this->assertTrue(mb_check_encoding($stored, 'UTF-8'), 'scrubbed to valid UTF-8');
                $this->assertStringStartsWith('Bad', $stored);
            } else {
                $this->assertSame($expected, $stored, $name);
            }
        }
    }

    public function test_created_by_is_cut_to_its_column_and_a_nameless_session_records_nobody(): void
    {
        $printer = $this->printer();
        $this->signIn(str_repeat('Ζ', 100));
        $container = $this->freshContainer();

        $this->createViaPost($container, ['printer' => $printer->getName(), 'xml' => '<epos-print>x</epos-print>']);
        $this->assertSame(str_repeat('Ζ', PrintJobCreator::CREATED_BY_LENGTH), $this->rowFor($printer->getName())['created_by']);

        // A session holding something that is not a User (a stale or foreign value) is nobody, not a 500.
        $other = $this->printer();
        $_SESSION['user'] = 'not a user';
        $this->createViaPost($this->freshContainer(), ['printer' => $other->getName(), 'xml' => '<epos-print>x</epos-print>']);
        $this->assertNull($this->rowFor($other->getName())['created_by']);
    }

    // ---------------------------------------------------------------- the test print

    public function test_the_test_print_is_titled_with_the_printer_and_stamped_with_the_session_user(): void
    {
        $printer = $this->printer();
        $user = $this->signIn('Owner Person');
        $container = $this->freshContainer();

        $response = $this->testPrint($container, $printer, [
            'xml' => '<epos-print>test</epos-print>',
            'title' => 'Not this one',
            'created_by' => 'Mallory',
        ]);

        $this->assertSame(201, $response->getStatusCode());
        $row = $this->rowFor($printer->getName());
        $this->assertSame('Δοκιμαστική σελίδα · ' . $printer->getName(), $row['title'], 'the title is the action\'s, not the body\'s');
        $this->assertSame($user->getFullName(), $row['created_by']);
    }

    // ---------------------------------------------------------------- GraphQL

    public function test_the_graphql_mutation_takes_title_optionally(): void
    {
        $schema = $this->schema();
        $withoutTitle = 'mutation { createPrintJob(printer: "p", xml: "<x/>") }';
        $withTitle = 'mutation { createPrintJob(printer: "p", xml: "<x/>", title: "Απόδειξη") }';

        // Schema-validated: the iOS app's call, without the argument, must remain a valid document.
        $this->assertSame([], DocumentValidator::validate($schema, Parser::parse($withoutTitle)));
        $this->assertSame([], DocumentValidator::validate($schema, Parser::parse($withTitle)));

        // And run, as the signed-in waiter the mutation requires.
        $user = $this->signIn('Floor Waiter', ['terminal']);
        $container = $this->freshContainer();
        $bare = $this->printer();
        $titled = $this->printer();

        $result = $this->mutate($container, str_replace('"p"', '"' . $bare->getName() . '"', $withoutTitle));
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertTrue($result['data']['createPrintJob']);
        $row = $this->rowFor($bare->getName());
        $this->assertNull($row['title']);
        $this->assertSame($user->getFullName(), $row['created_by']);

        $result = $this->mutate($container, str_replace('"p"', '"' . $titled->getName() . '"', $withTitle));
        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $row = $this->rowFor($titled->getName());
        $this->assertSame('Απόδειξη', $row['title']);
        $this->assertSame($user->getFullName(), $row['created_by']);
    }

    public function test_the_iOS_graphql_path_records_the_creator_though_the_container_resolved_before_the_token_did(): void
    {
        // The order /api/graph-ql really has: routes.php builds ApiTokenService while registering routes, which builds the
        // EntityManager, whose OnFlushListener resolves 'SessionUser' -- with nobody in $_SESSION yet, so PHP-DI caches
        // NULL. TokenAuthentication fills $_SESSION['user'] only afterwards. A creator wired through that cached entry
        // wrote created_by NULL for every iOS bill.
        unset($_SESSION['user']);
        $container = $this->freshContainer();
        $this->assertNull($container->get('SessionUser'), 'the entry is resolved, and cached, before anyone is signed in');
        $creator = $container->get(PrintJobCreator::class);
        $this->assertInstanceOf(PrintJobCreator::class, $creator);

        $user = $this->signIn('Token Waiter', ['terminal']);
        $this->assertNull($container->get('SessionUser'), 'and the container still hands out the stale NULL');
        $printer = $this->printer();

        $result = $this->mutate($container, 'mutation { createPrintJob(printer: "' . $printer->getName() . '", xml: "<x/>") }');

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame($user->getFullName(), $this->rowFor($printer->getName())['created_by']);
    }

    // ---------------------------------------------------------------- retention

    public function test_every_creation_path_prunes(): void
    {
        $this->signIn('Pruner', ['terminal']);
        $container = $this->freshContainer();
        $paths = [
            'POST /print-jobs/create' => function (Printer $p) use ($container): void {
                $this->createViaPost($container, ['printer' => $p->getName(), 'xml' => '<epos-print>x</epos-print>']);
            },
            'the test print' => function (Printer $p) use ($container): void {
                $this->testPrint($container, $p, ['xml' => '<epos-print>x</epos-print>']);
            },
            'the GraphQL mutation' => function (Printer $p) use ($container): void {
                $result = $this->mutate($container, 'mutation { createPrintJob(printer: "' . $p->getName() . '", xml: "<x/>") }');
                $this->assertArrayNotHasKey('errors', $result, json_encode($result));
            },
        ];

        foreach ($paths as $name => $create) {
            $printer = $this->printer();
            $old = $this->finishedJob($printer->getName(), 8);
            $recent = $this->finishedJob($printer->getName(), 6);
            $this->assertTrue($this->exists($old) && $this->exists($recent), $name . ': fixtures exist');

            $create($printer);

            $this->assertFalse($this->exists($old), $name . ' prunes a completed job past seven days');
            $this->assertTrue($this->exists($recent), $name . ' keeps a completed job inside seven days');
        }
    }

    public function test_prune_never_runs_in_the_device_endpoints(): void
    {
        $printer = $this->printer();
        $old = $this->finishedJob($printer->getName(), 8);
        $logger = new Logger('test');
        $logger->pushHandler(new NullHandler());
        $throttle = new LogThrottle($this->throttleDir);
        $printers = $this->container->get(PrintersRepository::class);

        $sdp = new Sdp($this->container->get(PrintJobsRepository::class), $printers, $logger, $throttle);
        $poll = $sdp(
            (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp')
                ->withParsedBody(['ConnectionType' => 'GetRequest', 'ID' => $printer->getName()]),
            new Response(),
            []
        );
        $this->assertSame(200, $poll->getStatusCode());

        $status = new PrinterStatus($printers, $logger, $throttle);
        $report = $status(
            (new ServerRequestFactory())->createServerRequest('POST', '/printers/status')
                ->withParsedBody([
                    'ConnectionType' => 'SetStatus',
                    'ID' => $printer->getName(),
                    'Status' => '<?xml version="1.0"?><Status><servicestatus><name>online</name><status>true</status></servicestatus></Status>',
                ]),
            new Response(),
            []
        );
        $this->assertSame(200, $report->getStatusCode());

        $this->assertTrue($this->exists($old), 'a poll and a status report leave an eight-day-old completed job alone');
    }

    public function test_the_container_hands_the_creator_the_session_user_lazily(): void
    {
        // The wiring itself: a creator resolved BEFORE anyone signs in still sees the session of the request it serves.
        $container = $this->freshContainer();
        $creator = $container->get(PrintJobCreator::class);
        $user = $this->signIn('Late Login');
        $printer = $this->printer();

        $creator->create($printer->getName(), '<epos-print>x</epos-print>', null, $this->now());

        $this->assertSame($user->getFullName(), $this->rowFor($printer->getName())['created_by']);
    }
}
