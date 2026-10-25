<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use DI\Container;
use DI\ContainerBuilder;
use Doctrine\ORM\EntityManager;
use Tests\Support\DatabaseTestCase;

/** The one line in app/dependencies.php that hands the logged-in user to every self-lockout guard. */
final class StaffSessionWiringTest extends DatabaseTestCase
{
    /**
     * A container of its own, because PHP-DI caches every resolved entry: the shared test container may already
     * hold 'SessionUser' (or a built StaffApiSupport) from an earlier test, resolved before this test set the
     * session. It shares the test's EntityManager so the person created here is visible inside its transaction.
     */
    private function freshContainer(): Container
    {
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $container = $builder->build();
        $container->set(EntityManager::class, $this->em);
        return $container;
    }

    public function test_the_container_reads_the_session_user_id_for_the_guards(): void
    {
        $me = StaffEntitiesTest::makeUser($this->em, 'Session Person', 'session-' . bin2hex(random_bytes(4)) . '@example.test');
        $_SESSION['user'] = $me;

        $support = $this->freshContainer()->get(StaffApiSupport::class);

        $this->assertSame($me->getId(), $support->sessionUserId());
    }

    public function test_with_nobody_logged_in_the_container_reports_no_session_user(): void
    {
        unset($_SESSION['user']);

        $this->assertNull($this->freshContainer()->get(StaffApiSupport::class)->sessionUserId());
    }
}
