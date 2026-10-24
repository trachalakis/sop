<?php

declare(strict_types=1);

namespace Tests\Functional;

use Domain\Entities\Role;
use Domain\Entities\User;
use PDO;
use Tests\Support\DatabaseTestCase;

require_once __DIR__ . '/../../migrations/lib/serialized_role_repair.php';

final class SerializedRoleRepairTest extends DatabaseTestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = $this->em->getConnection()->getNativeConnection();
        // The development database may still hold the real corrupt rows. Remove them inside this test's
        // transaction (rolled back in tearDown) so each case sees only its own fixtures.
        $this->pdo->exec("DELETE FROM roles WHERE name ~ '^a:\\d+:\\{'");
    }

    private function role(string $name): Role
    {
        $existing = $this->em->getRepository(Role::class)->findOneBy(['name' => $name]);
        return $existing ?? StaffEntitiesTest::makeRole($this->em, $name, ucfirst($name));
    }

    private function corruptRole(array $tokens): Role
    {
        $serialized = serialize($tokens);
        return StaffEntitiesTest::makeRole($this->em, $serialized, $serialized);
    }

    private function user(string $name, array $roles): User
    {
        return StaffEntitiesTest::makeUser($this->em, $name, 'repair-' . bin2hex(random_bytes(4)) . '@example.test', $roles, false);
    }

    /** @return string[] the names of the roles a user holds, sorted */
    private function roleNamesOf(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.name');
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function roleExists(string $name): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM roles WHERE name = ?');
        $stmt->execute([$name]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function snapshot(): string
    {
        return (string) $this->pdo->query(
            "SELECT (SELECT COALESCE(string_agg(id || ':' || name, ',' ORDER BY id), '') FROM roles) || '|' ||
                    (SELECT COALESCE(string_agg(user_id || '-' || role_id, ',' ORDER BY user_id, role_id), '') FROM user_roles)"
        )->fetchColumn();
    }

    private function allowTerminalViaPermission(): void
    {
        $this->pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (?, ?)')
            ->execute(['/test/repair-' . bin2hex(random_bytes(4)), 'webmaster,terminal']);
    }

    public function test_a_corrupt_row_is_expanded_into_the_roles_it_names(): void
    {
        $employee = $this->role('employee');
        $waiter = $this->role('waiter');
        $corrupt = $this->corruptRole(['employee', 'waiter', 'boh']);
        $a = $this->user('Repair A', [$corrupt]);
        $b = $this->user('Repair B', [$corrupt]);
        $corruptId = $corrupt->getId();

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame(['employee', 'waiter'], $this->roleNamesOf($a->getId()));
        $this->assertSame(['employee', 'waiter'], $this->roleNamesOf($b->getId()));
        $this->assertFalse($this->roleExists(serialize(['employee', 'waiter', 'boh'])));
        $this->assertFalse($this->roleExists('boh'));
        $this->assertSame([], $report['blockedBySlots']);
        $this->assertSame([], $report['rolesCreated']);
        $this->assertCount(1, $report['rows']);
        $row = $report['rows'][0];
        $this->assertSame($corruptId, $row['roleId']);
        $this->assertSame(['employee', 'waiter', 'boh'], $row['tokens']);
        $this->assertSame(['boh'], $row['droppedTokens']);
        $this->assertSame([$a->getId(), $b->getId()], $row['userIds']);
        $this->assertSame(4, $row['pairsCreated']);
    }

    public function test_a_token_named_by_a_permission_becomes_a_role(): void
    {
        // The development database may already hold the repaired terminal role.
        $this->pdo->exec("DELETE FROM roles WHERE name = 'terminal'");
        $this->allowTerminalViaPermission();
        $corrupt = $this->corruptRole(['terminal']);
        $user = $this->user('Repair Terminal', [$corrupt]);

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame(['terminal'], $report['rolesCreated']);
        $this->assertSame(['terminal'], $this->roleNamesOf($user->getId()));
        $this->assertSame('Terminal', $this->pdo->query("SELECT label FROM roles WHERE name = 'terminal'")->fetchColumn());
        $this->assertSame([], $report['rows'][0]['droppedTokens']);
        $this->assertSame(1, $report['rows'][0]['pairsCreated']);
    }

    public function test_a_custom_token_is_created_only_when_a_permission_names_it(): void
    {
        $named = 'custom_' . bin2hex(random_bytes(3));
        $unnamed = 'unnamed_' . bin2hex(random_bytes(3));
        $this->pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (?, ?)')
            ->execute(['/test/repair-' . $named, "webmaster, {$named}"]); // untrimmed on purpose
        $corrupt = $this->corruptRole([$named, $unnamed]);
        $user = $this->user('Repair Custom', [$corrupt]);

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame([$named], $report['rolesCreated']);
        $this->assertSame([$unnamed], $report['rows'][0]['droppedTokens']);
        $this->assertSame([$named], $this->roleNamesOf($user->getId()));
        $this->assertFalse($this->roleExists($unnamed));
    }

    public function test_a_pair_that_already_exists_is_not_duplicated(): void
    {
        $employee = $this->role('employee');
        $corrupt = $this->corruptRole(['employee']);
        $user = $this->user('Repair Both', [$corrupt, $employee]);

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame(0, $report['rows'][0]['pairsCreated']);
        $this->assertSame(['employee'], $this->roleNamesOf($user->getId()));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_roles WHERE user_id = ?');
        $stmt->execute([$user->getId()]);
        $this->assertSame(1, (int) $stmt->fetchColumn());
    }

    public function test_nothing_is_written_without_apply(): void
    {
        $this->role('employee');
        $this->role('waiter');
        $this->pdo->exec("DELETE FROM roles WHERE name = 'terminal'");
        $this->allowTerminalViaPermission();
        $corrupt = $this->corruptRole(['employee', 'terminal', 'boh']);
        $this->user('Repair Dry', [$corrupt]);
        $before = $this->snapshot();

        $dry = repair_serialized_roles($this->pdo, false);

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse($this->roleExists('terminal'));
        $this->assertSame(['terminal'], $dry['rolesCreated']);
        $this->assertSame(2, $dry['rows'][0]['pairsCreated']);

        $real = repair_serialized_roles($this->pdo, true);
        $this->assertSame($dry, $real, 'the dry run reports exactly what the real run does');
        $this->assertNotSame($before, $this->snapshot());
    }

    public function test_a_daily_slot_blocks_the_whole_repair(): void
    {
        $this->role('employee');
        $blocked = $this->corruptRole(['employee', 'blocked']);
        $other = $this->corruptRole(['employee', 'other']);
        $this->user('Repair Blocked', [$blocked]);
        $this->user('Repair Other', [$other]);
        $this->pdo->prepare('INSERT INTO daily_role_slots (date, role_id) VALUES (?, ?)')->execute(['2026-10-01', $blocked->getId()]);
        $before = $this->snapshot();

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame([$blocked->getId()], $report['blockedBySlots']);
        $this->assertSame($before, $this->snapshot(), 'a block writes nothing, not even for the unblocked corrupt row');
        $this->assertTrue($this->roleExists($other->getName()));
    }

    public function test_a_clean_table_is_a_no_op(): void
    {
        $before = $this->snapshot();

        $report = repair_serialized_roles($this->pdo, true);

        $this->assertSame(['rows' => [], 'rolesCreated' => [], 'blockedBySlots' => []], $report);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_repair_never_touches_the_transaction(): void
    {
        $this->corruptRole(['employee']);

        repair_serialized_roles($this->pdo, true);

        $this->assertTrue($this->pdo->inTransaction(), 'the caller owns the transaction');
        $this->assertSame(1, $this->em->getConnection()->getTransactionNestingLevel());
    }
}
