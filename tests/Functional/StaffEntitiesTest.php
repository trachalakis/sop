<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTime;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Role;
use Domain\Entities\Scan;
use Domain\Entities\User;
use Domain\Entities\UserPermission;
use Tests\Support\DatabaseTestCase;

final class StaffEntitiesTest extends DatabaseTestCase
{
    public static function makeRole(EntityManager $em, string $name, string $label, ?float $minimumManHours = null): Role
    {
        $role = new Role($name, $label, $minimumManHours);
        $em->persist($role);
        $em->flush();
        return $role;
    }

    /** $pin is the user's password: the constructor hashes it (the PIN is the password in this app). */
    public static function makeUser(EntityManager $em, string $name, string $email, array $roles = [], bool $active = true, string $pin = '1234'): User
    {
        $user = new User($active, $email, $pin, $name, 10.0, $roles);
        $user->setNotes(null);
        $em->persist($user);
        $em->flush();
        return $user;
    }

    public static function makeScan(EntityManager $em, User $user, string $checkIn, ?string $checkOut): Scan
    {
        $scan = new Scan(
            $user->getHourlyRate() ?? 0.0,
            new DateTime($checkIn),
            $checkOut === null ? null : new DateTime($checkOut),
            $user
        );
        $em->persist($scan);
        $em->flush();
        return $scan;
    }

    private function uniqueEmail(): string
    {
        return 'staff-' . bin2hex(random_bytes(4)) . '@example.test';
    }

    public function test_a_user_keeps_its_phone_number(): void
    {
        $user = self::makeUser($this->em, 'Phone Person', $this->uniqueEmail());
        $user->setPhone('6940000001');
        $this->em->flush();
        $id = $user->getId();
        $this->em->clear();

        $this->assertSame('6940000001', $this->em->find(User::class, $id)->getPhone());
    }

    public function test_a_phone_number_can_be_cleared(): void
    {
        $user = self::makeUser($this->em, 'Phone Person', $this->uniqueEmail());
        $user->setPhone('6940000001');
        $this->em->flush();
        $user->setPhone(null);
        $this->em->flush();
        $id = $user->getId();
        $this->em->clear();

        $this->assertNull($this->em->find(User::class, $id)->getPhone());
    }

    public function test_the_fixtures_build_a_user_with_roles_and_scans(): void
    {
        $role = self::makeRole($this->em, 'role_' . bin2hex(random_bytes(3)), 'Test role', 12.5);
        $user = self::makeUser($this->em, 'Fixture Person', $this->uniqueEmail(), [$role], false, '4321');
        $scan = self::makeScan($this->em, $user, '2026-10-01 09:00:00', null);
        $closed = self::makeScan($this->em, $user, '2026-10-02 09:00:00', '2026-10-02 17:00:00');
        [$userId, $scanId, $closedId] = [$user->getId(), $scan->getId(), $closed->getId()];
        $this->em->clear();

        $reloaded = $this->em->find(User::class, $userId);
        $this->assertFalse($reloaded->getIsActive());
        $this->assertTrue(password_verify('4321', $reloaded->getPasswordHash()));
        $this->assertSame(12.5, $reloaded->getRoles()[0]->getMinimumManHours());
        $this->assertNull($this->em->find(Scan::class, $scanId)->getCheckOut());
        $this->assertNotNull($this->em->find(Scan::class, $closedId)->getCheckOut());
    }

    public function test_a_permission_row_may_hold_no_roles_at_all(): void
    {
        // simple_array writes an empty list as NULL. A schema-diff tool would emit ALTER COLUMN allowed_roles SET
        // NOT NULL if the mapping said otherwise: that fails while an emptied row holds NULL, or reverts
        // allow_empty_permission_roles.php and makes the matrix's all-off cell fail again.
        $mapping = $this->em->getClassMetadata(UserPermission::class)->getFieldMapping('allowedRoles');
        $this->assertTrue($mapping->nullable, 'UserPermission::$allowedRoles must stay nullable: true');
        $this->assertSame('YES', $this->em->getConnection()->fetchOne(
            "SELECT is_nullable FROM information_schema.columns WHERE table_name = 'user_permissions' AND column_name = 'allowed_roles'"
        ), 'the allowed_roles column is nullable in the database');
    }

    public function test_the_phone_column_is_mapped_as_wide_as_the_database_column(): void
    {
        $mapping = $this->em->getClassMetadata(User::class)->getFieldMapping('phone');
        $this->assertSame(32, $mapping->length);
        $this->assertSame(32, (int) $this->em->getConnection()->fetchOne(
            "SELECT character_maximum_length FROM information_schema.columns WHERE table_name = 'users' AND column_name = 'phone'"
        ));
    }
}
