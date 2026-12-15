<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Entities\Role;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Domain\Repositories\UserPermissionsRepository;
use Middleware\Authorization;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\RecordingHandler;

/**
 * `migrations/lib/permission_roles.php` — the rule a permissions migration uses to ask which roles can already
 * reach a path, held to the answers `Middleware\Authorization` gives.
 *
 * It exists because a migration gets a bare PDO and no autoloader, so it cannot call the middleware: it is a
 * second implementation of one rule, and the only part of a permissions migration that can drift without anything
 * going red. The live install hides the drift completely — every role list the printers migration computes is
 * empty, so the rule decides nothing today — which is exactly why it is tested here instead: the next install, or
 * a re-run after the owner grants a role on the Staff page, is where a divergence would first be acted on.
 *
 * Each case below is run twice over the same rows: once through the rule, once through the middleware itself. The
 * middleware is handed the roles as the array `UserPermission::getAllowedRoles()` returns and the rule the
 * comma-separated string the column holds, because that representation difference is the migration's own problem
 * and not the rule under test.
 *
 * Pure unit: no database.
 */
final class PermissionRolesRuleTest extends TestCase
{
    /** Every role these cases ask about. `owner` is deliberately not among them; see the test below. */
    private const UNIVERSE = ['waiter', 'supervisor', 'employee', 'stranger'];

    /** @var callable(string, iterable<array{path: string, allowed_roles: ?string}>): list<string> */
    private $rule;

    protected function setUp(): void
    {
        $this->rule = require dirname(__DIR__, 2) . '/migrations/lib/permission_roles.php';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /**
     * @return array<string, array{0: list<array{path: string, allowed_roles: ?string}>, 1: string, 2: list<string>}>
     *         rows, the path asked about, and the roles that may reach it
     */
    public static function cases(): array
    {
        return [
            'an exact path' => [
                [['path' => '/admin/printers', 'allowed_roles' => 'supervisor']],
                '/admin/printers',
                ['supervisor'],
            ],
            // The reason a migration must ask instead of comparing strings.
            'a stored path that is a prefix of the one asked about' => [
                [['path' => '/admin/report', 'allowed_roles' => 'waiter,supervisor']],
                '/admin/reports',
                ['waiter', 'supervisor'],
            ],
            'a stored path with no leading slash, as half the live rows have none' => [
                [['path' => 'admin/api/orders', 'allowed_roles' => 'supervisor']],
                '/admin/api/orders/5',
                ['supervisor'],
            ],
            'a path no row matches' => [
                [['path' => '/admin/tables', 'allowed_roles' => 'supervisor']],
                '/admin/printers',
                [],
            ],
            'several rows matching at once, deduped' => [
                [
                    ['path' => '/admin/print', 'allowed_roles' => 'waiter,supervisor'],
                    ['path' => '/admin/printers', 'allowed_roles' => 'supervisor,employee'],
                    ['path' => '/admin/tables', 'allowed_roles' => 'stranger'],
                ],
                '/admin/printers',
                ['waiter', 'supervisor', 'employee'],
            ],
            // What this migration writes when there is nobody to copy from, and what the Staff page can leave.
            'a matching row with no roles at all' => [
                [['path' => '/admin/printers', 'allowed_roles' => null]],
                '/admin/printers',
                [],
            ],
            'a matching row whose roles are an empty string' => [
                [['path' => '/admin/printers', 'allowed_roles' => '']],
                '/admin/printers',
                [],
            ],
            'roles written with spaces around them' => [
                [['path' => '/admin/printers', 'allowed_roles' => ' supervisor , waiter ,, ']],
                '/admin/printers',
                ['supervisor', 'waiter'],
            ],
            // A live row, whose `*` is a quantifier on the escaped slash rather than a wildcard. Both
            // implementations read it the same way, which is the only claim being made about it.
            'the live /orders-app/* row against the app root' => [
                [['path' => '/orders-app/*', 'allowed_roles' => 'employee,terminal']],
                '/orders-app',
                ['employee', 'terminal'],
            ],
        ];
    }

    /**
     * @param list<array{path: string, allowed_roles: ?string}> $rows
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function test_the_rule_answers_the_roles_a_path_can_be_reached_with(array $rows, string $path, array $expected): void
    {
        $answer = ($this->rule)($path, $rows);

        sort($answer);
        sort($expected);
        $this->assertSame($expected, $answer);
    }

    /**
     * The same cases through the middleware: a role may open the path exactly when the rule names it. This is the
     * assertion that makes the second implementation safe — not that it returns some list, but that its list is
     * the one the thing it copies would act on.
     *
     * @param list<array{path: string, allowed_roles: ?string}> $rows
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function test_the_rule_agrees_with_the_authorization_middleware(array $rows, string $path, array $expected): void
    {
        foreach (self::UNIVERSE as $role) {
            $this->assertSame(
                in_array($role, $expected, true),
                $this->middlewareAllows($rows, $role, $path),
                sprintf('%s on %s', $role, $path)
            );
        }
    }

    /**
     * The column is free text, so a stored path may not compile — and this is the one case where the two
     * implementations differ, in noise rather than in judgement. The rule suppresses the diagnostic, because a
     * migration must not die on one bad row; the middleware does not, so it emits a PHP warning and then denies.
     * **Both decide the same thing**, which is all a migration rests on.
     *
     * The warning is caught here rather than left to redden the suite, and then asserted: if the middleware is
     * ever fixed to suppress it, this test says so instead of quietly keeping a claim that has stopped being
     * true. No live row is uncompilable, so nothing is being worked around.
     *
     * It is kept out of the shared cases above because every one of those runs the middleware four times, and a
     * warning per run is noise in a suite that is otherwise silent.
     */
    public function test_an_uncompilable_row_is_denied_by_both_and_only_the_middleware_complains(): void
    {
        $rows = [
            ['path' => '/admin/printers[', 'allowed_roles' => 'stranger'],
            ['path' => '/admin/printers', 'allowed_roles' => 'supervisor'],
        ];

        $this->assertSame(['supervisor'], ($this->rule)('/admin/printers', $rows), 'the bad row matches nothing');

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_WARNING);
        try {
            $this->assertFalse($this->middlewareAllows($rows, 'stranger', '/admin/printers'), 'the bad row grants nothing');
            $this->assertTrue($this->middlewareAllows($rows, 'supervisor', '/admin/printers'), 'the good row still grants');
        } finally {
            restore_error_handler();
        }

        $this->assertNotSame([], $warnings, 'the middleware still warns on a row that cannot compile');
        foreach ($warnings as $message) {
            $this->assertStringContainsString('Compilation failed', $message);
        }
    }

    /**
     * `owner` is the one role the two deliberately answer differently, and the migration is written around
     * it: the middleware lets it through whatever the rows say, the permission matrix refuses to store it, and the
     * rule reports only what is stored. A migration that copied the rule's answer without subtracting it would
     * write a role into `allowed_roles` that the matrix then cannot show.
     */
    public function test_owner_bypasses_the_middleware_and_the_rule_does_not_claim_otherwise(): void
    {
        $rows = [['path' => '/admin/printers', 'allowed_roles' => null]];

        $this->assertSame([], ($this->rule)('/admin/printers', $rows), 'the rule reports what is stored: nobody');
        $this->assertTrue($this->middlewareAllows($rows, 'owner', '/admin/printers'), 'the middleware bypasses');
        $this->assertFalse($this->middlewareAllows($rows, 'supervisor', '/admin/printers'), 'and only for owner');
    }

    /**
     * Whether the middleware runs the handler for a user holding exactly this one role.
     *
     * @param list<array{path: string, allowed_roles: ?string}> $rows
     */
    private function middlewareAllows(array $rows, string $role, string $path): bool
    {
        $repository = $this->createMock(UserPermissionsRepository::class);
        $repository->method('findAll')->willReturn(array_map(function (array $row): UserPermission {
            $permission = $this->createMock(UserPermission::class);
            $permission->method('getPath')->willReturn($row['path']);
            // The array form of the same column: Doctrine's simple_array, which is what the entity returns.
            $permission->method('getAllowedRoles')->willReturn(
                array_values(array_filter(array_map('trim', explode(',', (string) ($row['allowed_roles'] ?? '')))))
            );

            return $permission;
        }, $rows));

        $entity = $this->createMock(Role::class);
        $entity->method('getName')->willReturn($role);
        $user = $this->createMock(User::class);
        $user->method('getRoles')->willReturn([$entity]);
        $_SESSION['user'] = $user;

        $handler = new RecordingHandler();
        (new Authorization($repository))->process(
            (new ServerRequestFactory())->createServerRequest('GET', $path),
            $handler
        );

        return $handler->called;
    }
}
