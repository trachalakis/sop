<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Login;
use Domain\Entities\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/** Where `/login` sends a user once they sign in: the first match of owner, terminal, employee, waiter. */
final class LoginRedirectTest extends DatabaseTestCase
{
    /** @return array<string, array{0: list<string>, 1: ?string}> */
    public static function landings(): array
    {
        return [
            'owner' => [['owner'], '/admin/'],
            'manager lands on the back office too' => [['manager'], '/admin/'],
            'manager beats terminal and employee' => [['manager', 'terminal', 'employee'], '/admin/'],
            'owner beats everything' => [['owner', 'terminal', 'employee', 'waiter'], '/admin/'],
            'terminal lands on take-away' => [['terminal'], '/take-out/'],
            'terminal beats employee' => [['terminal', 'employee'], '/take-out/'],
            'employee' => [['employee'], '/users-app/'],
            'employee who is also a waiter keeps the employee home' => [['employee', 'waiter'], '/users-app/'],
            'a waiter alone lands on the orders app' => [['waiter'], '/orders-app/'],
            'a waiter with a job role only' => [['waiter', 'cook'], '/orders-app/'],
            'no landing role: signed in, sent nowhere' => [['cook'], null],
        ];
    }

    /** @param list<string> $roleNames */
    #[DataProvider('landings')]
    public function test_the_landing_page_by_role(array $roleNames, ?string $location): void
    {
        $roles = [];
        foreach ($roleNames as $name) {
            $roles[] = $this->em->getRepository(Role::class)->findOneBy(['name' => $name])
                ?? StaffEntitiesTest::makeRole($this->em, $name, ucfirst($name));
        }
        $email = 'login-' . bin2hex(random_bytes(4)) . '@example.test';
        StaffEntitiesTest::makeUser($this->em, 'Lena Login', $email, $roles, true, '12345678');

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/login')
            ->withParsedBody(['emailAddress' => $email, 'password' => '12345678']);
        $response = $this->container->get(Login::class)($request, new Response());

        if ($location === null) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('', $response->getHeaderLine('Location'));

            return;
        }
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($location, $response->getHeaderLine('Location'));
    }
}
