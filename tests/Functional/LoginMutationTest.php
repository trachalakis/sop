<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use Domain\Repositories\UsersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class LoginMutationTest extends DatabaseTestCase
{
    private function execute(string $query, array $vars = []): array
    {
        $schema = new Schema([
            'query' => new AdminQueryType(),
            'mutation' => new MutationType(),
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            $query,
            null,
            $this->container,
            $vars
        );

        return $result->toArray();
    }

    public function test_login_with_wrong_password_returns_no_token(): void
    {
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        if (count($users) === 0) {
            $this->markTestSkipped('No active users to test login.');
        }
        $email = $users[0]->getEmailAddress();

        $result = $this->execute(
            'mutation($e: String!, $p: String!) { login(emailAddress: $e, password: $p) { token } }',
            ['e' => $email, 'p' => 'definitely-not-the-password']
        );

        // login returns null data (with an error) when credentials are invalid.
        $this->assertNull($result['data']['login'] ?? null);
    }
}
