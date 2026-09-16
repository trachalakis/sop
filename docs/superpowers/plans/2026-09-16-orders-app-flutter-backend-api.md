# Orders App Flutter Rewrite — Backend API Implementation Plan (Plan 1 of 2)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a token-authenticated GraphQL API (`POST /api/graph-ql`) with mutations for the orders-app write operations, so a native Flutter client can create/update/pay/transfer/print orders against the existing backend — without modifying the current web orders app.

**Architecture:** All new files. A new `/api/graph-ql` endpoint composes a GraphQL schema of the existing read-only `AdminQueryType` plus a new `MutationType`. A `TokenAuthentication` middleware authenticates Bearer tokens against a new `api_tokens` table and injects the resolved user into `$_SESSION['user']` for the request (so existing resolvers that read `$_SESSION['user']` work unchanged). Complex mutations accept a custom `Json` scalar and reuse the exact write logic of the existing Action classes; simple mutations use typed args.

**Tech Stack:** PHP 8, Slim 4, Doctrine ORM 3, PostgreSQL, `webonyx/graphql-php`, PHPUnit (new dev dependency), DDEV for all PHP/Composer commands.

**Spec:** `docs/superpowers/specs/2026-09-16-orders-app-flutter-rewrite-design.md`

## Global Constraints

- **Do not modify the existing web orders app.** No edits to `src/templates/orders_app/*`, `src/Application/Actions/OrdersApp/*`, `src/Application/Actions/Admin/CreatePrintJob.php`, `src/Application/Actions/Admin/GraphQl.php`, the `/orders-app/*` routes, or the `/admin/graph-ql` route. (Two existing files ARE edited, and only additively: `app/routes.php` to register the new group, and `app/dependencies.php` to bind new repositories. No existing lines are changed — only new lines added.)
- **New files only** for all logic: new endpoint action, `MutationType`, mutation resolvers, `Json` scalar, `TokenAuthentication` middleware, `ApiToken` entity/repository, `ApiTokenService`, `RoleAuthorizer`, migration.
- **Auth:** opaque DB tokens (not JWT). Store only `hash('sha256', $rawToken)`, never the raw token. Orders mutations require an **active** user with role `terminal` or `webmaster`.
- **No caching** on `/api/graph-ql` (unlike `/admin/graph-ql`): responses are per-user and include mutations.
- **All PHP/Composer commands run via `ddev`** (e.g. `ddev composer ...`, `ddev exec php ...`). The DDEV URL is `https://sop.ddev.site`.
- **Migrations** are standalone scripts in `migrations/`, run manually: `ddev exec php migrations/<file>.php`. No migration runner.
- **Token TTL:** 30 days from issue (`expires_at = created_at + 30 days`).

---

## File Structure

**New files:**
- `src/Domain/Entities/ApiToken.php` — Doctrine entity for `api_tokens`.
- `src/Domain/Repositories/ApiTokensRepository.php` — persist/delete/findValidByHash.
- `src/Application/Services/ApiTokenService.php` — generate raw token, hash, create-for-user, resolve-valid-token, revoke.
- `src/Application/Services/RoleAuthorizer.php` — role-membership check.
- `src/Application/GraphQl/Types/JsonType.php` — custom `Json` scalar.
- `src/Application/GraphQl/Types/AuthPayloadType.php` — `{ token, user }` output type.
- `src/Application/GraphQl/Types/MutationType.php` — mutation root with 6 mutations.
- `src/Middleware/TokenAuthentication.php` — Bearer-token PSR-15 middleware.
- `src/Application/Actions/Api/ApiGraphQl.php` — the `/api/graph-ql` endpoint action.
- `migrations/add_api_tokens.php` — creates the `api_tokens` table.
- `phpunit.xml` — PHPUnit config.
- `tests/bootstrap.php` — builds the DI container for tests.
- `tests/Support/DatabaseTestCase.php` — base test case with transactional rollback.
- `tests/Unit/ApiTokenServiceTest.php`
- `tests/Unit/RoleAuthorizerTest.php`
- `tests/Functional/LoginMutationTest.php`
- `tests/Functional/TokenAuthenticationTest.php`
- `tests/Functional/OrderMutationsTest.php`

**Existing files edited (additive only):**
- `app/dependencies.php` — add bindings for `ApiTokensRepository`, `ApiTokenService`, `RoleAuthorizer`.
- `app/routes.php` — add `use` lines and the `/api` route group.

---

## Task 1: PHPUnit test harness

**Files:**
- Create: `phpunit.xml`, `tests/bootstrap.php`, `tests/Support/DatabaseTestCase.php`
- Modify: `composer.json` (via `ddev composer require --dev`)

**Interfaces:**
- Produces: `Tests\Support\DatabaseTestCase` — base class exposing `protected ContainerInterface $container` and a per-test DBAL transaction that is rolled back in `tearDown()`, so tests never persist data. Subclasses call `$this->container->get(...)`.

- [ ] **Step 1: Install PHPUnit**

Run:
```bash
ddev composer require --dev phpunit/phpunit ^11
```
Expected: `phpunit/phpunit` added under `require-dev` in `composer.json`.

- [ ] **Step 2: Add PSR-4 autoload for tests**

Edit `composer.json` — inside the existing `"autoload-dev"` block (create it if absent) add:
```json
"autoload-dev": {
    "psr-4": {
        "Tests\\": "tests/"
    }
}
```
Then run:
```bash
ddev composer dump-autoload
```

- [ ] **Step 3: Write `phpunit.xml`**

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="tests/bootstrap.php"
         colors="true"
         cacheDirectory=".phpunit.cache">
    <testsuites>
        <testsuite name="unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="functional">
            <directory>tests/Functional</directory>
        </testsuite>
    </testsuites>
</phpunit>
```

- [ ] **Step 4: Write `tests/bootstrap.php`**

```php
<?php

declare(strict_types=1);

use DI\ContainerBuilder;

require __DIR__ . '/../vendor/autoload.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Tests run in CLI; give resolvers that read $_SESSION a real array to use.
    $_SESSION = [];
}

$containerBuilder = new ContainerBuilder();

$settings = require __DIR__ . '/../app/settings.php';
$settings($containerBuilder);

$dependencies = require __DIR__ . '/../app/dependencies.php';
$dependencies($containerBuilder);

/** @var \Psr\Container\ContainerInterface $container */
$GLOBALS['test_container'] = $containerBuilder->build();
```

- [ ] **Step 5: Write `tests/Support/DatabaseTestCase.php`**

```php
<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

abstract class DatabaseTestCase extends TestCase
{
    protected ContainerInterface $container;
    protected EntityManager $em;

    protected function setUp(): void
    {
        $this->container = $GLOBALS['test_container'];
        $this->em = $this->container->get(EntityManager::class);

        // Isolate every test: open a transaction now, roll it back in tearDown.
        // Doctrine's flush() will run inside this transaction and never commit.
        $connection = $this->em->getConnection();
        $connection->setNestTransactionsWithSavepoints(true);
        $connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        $this->em->clear();
        $_SESSION = [];
    }
}
```

- [ ] **Step 6: Verify the harness loads**

Create a temporary `tests/Unit/SmokeTest.php`:
```php
<?php
declare(strict_types=1);
namespace Tests\Unit;
use Tests\Support\DatabaseTestCase;
final class SmokeTest extends DatabaseTestCase
{
    public function test_container_boots(): void
    {
        $this->assertNotNull($this->container->get(\Doctrine\ORM\EntityManager::class));
    }
}
```
Run:
```bash
ddev exec vendor/bin/phpunit --testsuite unit
```
Expected: 1 passing test.

- [ ] **Step 7: Remove the smoke test and commit**

```bash
rm tests/Unit/SmokeTest.php
git add phpunit.xml tests/bootstrap.php tests/Support/DatabaseTestCase.php composer.json composer.lock
git commit -m "test: add PHPUnit harness with transactional DatabaseTestCase"
```

---

## Task 2: ApiToken entity, repository, migration, DI binding

**Files:**
- Create: `src/Domain/Entities/ApiToken.php`, `src/Domain/Repositories/ApiTokensRepository.php`, `migrations/add_api_tokens.php`
- Modify: `app/dependencies.php` (add binding)

**Interfaces:**
- Produces:
  - `Domain\Entities\ApiToken` with: `getId(): int`, `getUser(): User`, `setUser(User)`, `getTokenHash(): string`, `setTokenHash(string)`, `getDeviceName(): ?string`, `setDeviceName(?string)`, `getCreatedAt(): DateTimeImmutable`, `setCreatedAt(DateTimeImmutable)`, `getLastUsedAt(): ?DateTimeImmutable`, `setLastUsedAt(?DateTimeImmutable)`, `getExpiresAt(): DateTimeImmutable`, `setExpiresAt(DateTimeImmutable)`.
  - `Domain\Repositories\ApiTokensRepository` with: `persist(ApiToken): void`, `delete(ApiToken): void`, `findValidByHash(string $tokenHash, DateTimeImmutable $now): ?ApiToken`.

- [ ] **Step 1: Write the `ApiToken` entity**

`src/Domain/Entities/ApiToken.php`:
```php
<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\ApiTokensRepository;
use DateTimeImmutable;

#[ORM\Entity(repositoryClass: ApiTokensRepository::class)]
#[ORM\Table(name: 'api_tokens')]
class ApiToken
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    private User $user;

    #[ORM\Column(type: 'string', name: 'token_hash', unique: true)]
    private string $tokenHash;

    #[ORM\Column(type: 'string', name: 'device_name', nullable: true)]
    private ?string $deviceName = null;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_used_at', nullable: true)]
    private ?DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'expires_at')]
    private DateTimeImmutable $expiresAt;

    public function getId(): int { return $this->id; }

    public function getUser(): User { return $this->user; }
    public function setUser(User $user): void { $this->user = $user; }

    public function getTokenHash(): string { return $this->tokenHash; }
    public function setTokenHash(string $tokenHash): void { $this->tokenHash = $tokenHash; }

    public function getDeviceName(): ?string { return $this->deviceName; }
    public function setDeviceName(?string $deviceName): void { $this->deviceName = $deviceName; }

    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(DateTimeImmutable $createdAt): void { $this->createdAt = $createdAt; }

    public function getLastUsedAt(): ?DateTimeImmutable { return $this->lastUsedAt; }
    public function setLastUsedAt(?DateTimeImmutable $lastUsedAt): void { $this->lastUsedAt = $lastUsedAt; }

    public function getExpiresAt(): DateTimeImmutable { return $this->expiresAt; }
    public function setExpiresAt(DateTimeImmutable $expiresAt): void { $this->expiresAt = $expiresAt; }
}
```

- [ ] **Step 2: Write the repository**

`src/Domain/Repositories/ApiTokensRepository.php`:
```php
<?php

declare(strict_types=1);

namespace Domain\Repositories;

use DateTimeImmutable;
use Domain\Entities\ApiToken;
use Doctrine\ORM\EntityRepository;

class ApiTokensRepository extends EntityRepository
{
    public function persist(ApiToken $apiToken): void
    {
        $this->getEntityManager()->persist($apiToken);
        $this->getEntityManager()->flush();
    }

    public function delete(ApiToken $apiToken): void
    {
        $this->getEntityManager()->remove($apiToken);
        $this->getEntityManager()->flush();
    }

    public function findValidByHash(string $tokenHash, DateTimeImmutable $now): ?ApiToken
    {
        return $this->createQueryBuilder('t')
            ->where('t.tokenHash = :hash')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
```

- [ ] **Step 3: Bind the repository in `app/dependencies.php`**

Add a `use` line near the other repository `use` statements:
```php
use Domain\Repositories\ApiTokensRepository;
use Domain\Entities\ApiToken;
```
Add a binding alongside the other repository bindings (e.g. after the `OrdersRepository::class` binding):
```php
        ApiTokensRepository::class => function (ContainerInterface $c) {
            $em = $c->get(EntityManager::class);

            return $em->getRepository(ApiToken::class);
        },
```

- [ ] **Step 4: Write the migration**

`migrations/add_api_tokens.php`:
```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

$envFile = __DIR__ . '/../app/.env';
if (!file_exists($envFile)) {
    die("Error: .env file not found at {$envFile}\n");
}

foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $_ENV[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

$host     = $_ENV['DB_HOST']     ?? '';
$username  = $_ENV['DB_USERNAME'] ?? '';
$password  = $_ENV['DB_PASSWORD'] ?? '';
$dbName    = $_ENV['DB_NAME']     ?? '';

$dsn = "pgsql:host={$host};dbname={$dbName}";

try {
    $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    die("Connection failed: " . $e->getMessage() . "\n");
}

echo "Connected to database '{$dbName}'.\n";

$pdo->exec("
    CREATE TABLE IF NOT EXISTS api_tokens (
        id           SERIAL PRIMARY KEY,
        user_id      INTEGER NOT NULL REFERENCES users(id),
        token_hash   VARCHAR(255) NOT NULL UNIQUE,
        device_name  VARCHAR(255) NULL,
        created_at   TIMESTAMP(0) WITH TIME ZONE NOT NULL,
        last_used_at TIMESTAMP(0) WITH TIME ZONE NULL,
        expires_at   TIMESTAMP(0) WITH TIME ZONE NOT NULL
    );
");
$pdo->exec("CREATE INDEX IF NOT EXISTS idx_api_tokens_token_hash ON api_tokens (token_hash);");

echo "Created table 'api_tokens'.\n";
```

Note: confirm the users table is named `users` before running — check with `ddev exec php -r "..."` or the `User` entity's `#[ORM\Table]`. If it differs, adjust the `REFERENCES` clause.

- [ ] **Step 5: Run the migration**

```bash
ddev exec php migrations/add_api_tokens.php
```
Expected output: `Created table 'api_tokens'.`

- [ ] **Step 6: Verify the table via Doctrine**

Run:
```bash
ddev exec php -r "require 'vendor/autoload.php'; \$s=require 'app/settings.php'; \$d=require 'app/dependencies.php'; \$b=new DI\ContainerBuilder(); \$s(\$b); \$d(\$b); \$c=\$b->build(); \$em=\$c->get(Doctrine\ORM\EntityManager::class); var_dump(\$em->getRepository(Domain\Entities\ApiToken::class)->findAll());"
```
Expected: `array(0) {}` (empty, no error) — proves the entity maps to the new table.

- [ ] **Step 7: Commit**

```bash
git add src/Domain/Entities/ApiToken.php src/Domain/Repositories/ApiTokensRepository.php migrations/add_api_tokens.php app/dependencies.php
git commit -m "feat: add api_tokens entity, repository and migration"
```

---

## Task 3: ApiTokenService (TDD)

**Files:**
- Create: `src/Application/Services/ApiTokenService.php`, `tests/Unit/ApiTokenServiceTest.php`
- Modify: `app/dependencies.php` (bind service)

**Interfaces:**
- Consumes: `ApiTokensRepository` (Task 2).
- Produces: `Application\Services\ApiTokenService`:
  - `hash(string $rawToken): string` — returns `hash('sha256', $rawToken)`.
  - `createForUser(User $user, ?string $deviceName, DateTimeImmutable $now): string` — creates+persists an `ApiToken` (expires 30 days after `$now`), returns the **raw** token.
  - `resolveValidToken(string $rawToken, DateTimeImmutable $now): ?ApiToken` — looks up by hash, returns the token if unexpired, updating `lastUsedAt` to `$now` and persisting; else null.
  - `revoke(ApiToken $token): void` — deletes it.

- [ ] **Step 1: Write the failing test**

`tests/Unit/ApiTokenServiceTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Domain\Repositories\ApiTokensRepository;
use Domain\Repositories\UsersRepository;
use Tests\Support\DatabaseTestCase;

final class ApiTokenServiceTest extends DatabaseTestCase
{
    private function service(): ApiTokenService
    {
        return new ApiTokenService($this->container->get(ApiTokensRepository::class));
    }

    private function anyActiveUser()
    {
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        if (count($users) === 0) {
            $this->markTestSkipped('No active users in the database to test with.');
        }
        return $users[0];
    }

    public function test_hash_is_sha256_of_raw_token(): void
    {
        $this->assertSame(hash('sha256', 'abc'), $this->service()->hash('abc'));
    }

    public function test_create_returns_raw_token_and_persists_hash(): void
    {
        $now = new DateTimeImmutable('2026-09-16 12:00:00');
        $service = $this->service();

        $raw = $service->createForUser($this->anyActiveUser(), 'iPhone 15', $now);

        $this->assertNotEmpty($raw);
        $resolved = $service->resolveValidToken($raw, $now->modify('+1 day'));
        $this->assertNotNull($resolved);
        $this->assertSame('iPhone 15', $resolved->getDeviceName());
    }

    public function test_resolve_returns_null_for_expired_token(): void
    {
        $now = new DateTimeImmutable('2026-09-16 12:00:00');
        $service = $this->service();

        $raw = $service->createForUser($this->anyActiveUser(), null, $now);

        $this->assertNull($service->resolveValidToken($raw, $now->modify('+31 days')));
    }

    public function test_resolve_returns_null_for_unknown_token(): void
    {
        $this->assertNull(
            $this->service()->resolveValidToken('does-not-exist', new DateTimeImmutable())
        );
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite unit --filter ApiTokenServiceTest
```
Expected: FAIL — `Class "Application\Services\ApiTokenService" not found`.

- [ ] **Step 3: Implement the service**

`src/Application/Services/ApiTokenService.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Services;

use DateTimeImmutable;
use Domain\Entities\ApiToken;
use Domain\Entities\User;
use Domain\Repositories\ApiTokensRepository;

final class ApiTokenService
{
    public function __construct(private ApiTokensRepository $apiTokensRepository)
    {
    }

    public function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public function createForUser(User $user, ?string $deviceName, DateTimeImmutable $now): string
    {
        $rawToken = bin2hex(random_bytes(32));

        $apiToken = new ApiToken();
        $apiToken->setUser($user);
        $apiToken->setTokenHash($this->hash($rawToken));
        $apiToken->setDeviceName($deviceName);
        $apiToken->setCreatedAt($now);
        $apiToken->setLastUsedAt(null);
        $apiToken->setExpiresAt($now->modify('+30 days'));

        $this->apiTokensRepository->persist($apiToken);

        return $rawToken;
    }

    public function resolveValidToken(string $rawToken, DateTimeImmutable $now): ?ApiToken
    {
        $apiToken = $this->apiTokensRepository->findValidByHash($this->hash($rawToken), $now);

        if ($apiToken === null) {
            return null;
        }

        $apiToken->setLastUsedAt($now);
        $this->apiTokensRepository->persist($apiToken);

        return $apiToken;
    }

    public function revoke(ApiToken $token): void
    {
        $this->apiTokensRepository->delete($token);
    }
}
```

- [ ] **Step 4: Bind the service in `app/dependencies.php`**

Add near the other bindings:
```php
        Application\Services\ApiTokenService::class => function (ContainerInterface $c) {
            return new Application\Services\ApiTokenService(
                $c->get(Domain\Repositories\ApiTokensRepository::class)
            );
        },
```

- [ ] **Step 5: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite unit --filter ApiTokenServiceTest
```
Expected: PASS (4 tests; the two that need a user will skip only if the DB has no active users — the dev DB should have at least one).

- [ ] **Step 6: Commit**

```bash
git add src/Application/Services/ApiTokenService.php tests/Unit/ApiTokenServiceTest.php app/dependencies.php
git commit -m "feat: add ApiTokenService with tests"
```

---

## Task 4: RoleAuthorizer (TDD)

**Files:**
- Create: `src/Application/Services/RoleAuthorizer.php`, `tests/Unit/RoleAuthorizerTest.php`

**Interfaces:**
- Produces: `Application\Services\RoleAuthorizer`:
  - `hasAnyRole(User $user, array $roleNames): bool` — true if the user is active AND has at least one role whose `getName()` is in `$roleNames`.
  - `const ORDERS_ROLES = ['terminal', 'webmaster']`.

- [ ] **Step 1: Write the failing test**

`tests/Unit/RoleAuthorizerTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\RoleAuthorizer;
use Domain\Entities\Role;
use Domain\Entities\User;
use PHPUnit\Framework\TestCase;

final class RoleAuthorizerTest extends TestCase
{
    private function userWithRoles(bool $active, array $roleNames): User
    {
        $roles = array_map(function (string $name) {
            $role = $this->createMock(Role::class);
            $role->method('getName')->willReturn($name);
            return $role;
        }, $roleNames);

        $user = $this->createMock(User::class);
        $user->method('getIsActive')->willReturn($active);
        $user->method('getRoles')->willReturn($roles);

        return $user;
    }

    public function test_active_user_with_matching_role_is_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(true, ['terminal']);

        $this->assertTrue($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }

    public function test_inactive_user_is_not_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(false, ['terminal']);

        $this->assertFalse($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }

    public function test_user_without_matching_role_is_not_authorized(): void
    {
        $authorizer = new RoleAuthorizer();
        $user = $this->userWithRoles(true, ['employee']);

        $this->assertFalse($authorizer->hasAnyRole($user, RoleAuthorizer::ORDERS_ROLES));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite unit --filter RoleAuthorizerTest
```
Expected: FAIL — `Class "Application\Services\RoleAuthorizer" not found`.

- [ ] **Step 3: Implement the authorizer**

`src/Application/Services/RoleAuthorizer.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Services;

use Domain\Entities\User;

final class RoleAuthorizer
{
    public const ORDERS_ROLES = ['terminal', 'webmaster'];

    public function hasAnyRole(User $user, array $roleNames): bool
    {
        if (!$user->getIsActive()) {
            return false;
        }

        foreach ($user->getRoles() as $role) {
            if (in_array($role->getName(), $roleNames, true)) {
                return true;
            }
        }

        return false;
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite unit --filter RoleAuthorizerTest
```
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Application/Services/RoleAuthorizer.php tests/Unit/RoleAuthorizerTest.php
git commit -m "feat: add RoleAuthorizer with tests"
```

---

## Task 5: Json scalar + AuthPayload type + MutationType with `login` (TDD)

**Files:**
- Create: `src/Application/GraphQl/Types/JsonType.php`, `src/Application/GraphQl/Types/AuthPayloadType.php`, `src/Application/GraphQl/Types/MutationType.php`, `tests/Functional/LoginMutationTest.php`

**Interfaces:**
- Consumes: `Types::user()` (existing `UserType`), `ApiTokenService` (Task 3), `RoleAuthorizer` (Task 4), `UsersRepository` (existing). Resolvers read dependencies from `$context` (the DI container), matching the existing query resolvers' pattern (`$context->get(SomeRepository::class)`).
- Produces:
  - `Application\GraphQl\Types\JsonType` — a `ScalarType` named `Json` that passes values through (`serialize`/`parseValue` return the value as-is; `parseLiteral` throws, since JSON is only sent as a variable/string).
  - `Application\GraphQl\Types\AuthPayloadType` — `ObjectType` `AuthPayload { token: String!, user: User! }`, resolved from an array `['token' => string, 'user' => User]` via a `FieldResolver`-style array accessor.
  - `Application\GraphQl\Types\MutationType` — `ObjectType` named `Mutation`, first field `login(emailAddress: String!, password: String!): AuthPayload!`.

- [ ] **Step 1: Write the failing test**

`tests/Functional/LoginMutationTest.php`:
```php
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
```

Note: we deliberately do not test the success path with a real password (unknown in the dev DB). The success path is exercised end-to-end in Task 7's manual verification and Task 6's middleware test uses `ApiTokenService` directly.

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter LoginMutationTest
```
Expected: FAIL — `Class "Application\GraphQl\Types\MutationType" not found`.

- [ ] **Step 3: Implement the `Json` scalar**

`src/Application/GraphQl/Types/JsonType.php`:
```php
<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Type\Definition\ScalarType;

/**
 * Pass-through JSON scalar. Values are sent as GraphQL variables (already
 * decoded to PHP arrays by graphql-php) and returned to resolvers as-is.
 */
final class JsonType extends ScalarType
{
    public string $name = 'Json';

    public function serialize($value)
    {
        return $value;
    }

    public function parseValue($value)
    {
        return $value;
    }

    public function parseLiteral(Node $valueNode, ?array $variables = null)
    {
        throw new Error('Json scalar must be provided as a variable, not an inline literal.');
    }
}
```

- [ ] **Step 4: Implement the `AuthPayload` type**

`src/Application/GraphQl/Types/AuthPayloadType.php`:
```php
<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class AuthPayloadType extends ObjectType
{
    public function __construct()
    {
        parent::__construct([
            'name' => 'AuthPayload',
            'fields' => [
                'token' => ['type' => Type::nonNull(Type::string())],
                'user' => ['type' => Type::nonNull(Types::user())],
            ],
            // Payload is a plain associative array ['token' => ..., 'user' => ...].
            'resolveField' => function ($payload, $args, $context, $info) {
                return $payload[$info->fieldName] ?? null;
            },
        ]);
    }
}
```

- [ ] **Step 5: Implement `MutationType` with `login`**

`src/Application/GraphQl/Types/MutationType.php`:
```php
<?php

declare(strict_types=1);

namespace Application\GraphQl\Types;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Domain\Repositories\UsersRepository;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

class MutationType extends ObjectType
{
    public function __construct()
    {
        parent::__construct([
            'name' => 'Mutation',
            'fields' => [
                'login' => [
                    'type' => Type::nonNull(Types::authPayload()),
                    'args' => [
                        'emailAddress' => Type::nonNull(Type::string()),
                        'password' => Type::nonNull(Type::string()),
                        'deviceName' => Type::string(),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $user = $context->get(UsersRepository::class)->findOneBy([
                            'emailAddress' => $args['emailAddress'],
                            'isActive' => true,
                        ]);

                        if ($user === null || !password_verify($args['password'], $user->getPasswordHash())) {
                            throw new Error('Invalid credentials.');
                        }

                        $rawToken = $context->get(ApiTokenService::class)->createForUser(
                            $user,
                            $args['deviceName'] ?? null,
                            new DateTimeImmutable()
                        );

                        return ['token' => $rawToken, 'user' => $user];
                    },
                ],
            ],
        ]);
    }
}
```

- [ ] **Step 6: Register `authPayload()` and `json()` in `Types.php`**

`Types.php` is part of the GraphQL type registry, not the web orders app, so extending it is allowed. Add two methods inside the `Types` class (alongside the existing `user()` etc.):
```php
    public static function authPayload()
    {
        return static::get(AuthPayloadType::class);
    }

    public static function json()
    {
        return static::get(JsonType::class);
    }
```
Note: `Types::get()` derives the cache key by stripping a trailing `Type` and lowercasing, so `AuthPayloadType` → `authpayload` and `JsonType` → `json`. This is consistent with every other registered type.

- [ ] **Step 7: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter LoginMutationTest
```
Expected: PASS (invalid-credentials path returns null `login` data).

- [ ] **Step 8: Commit**

```bash
git add src/Application/GraphQl/Types/JsonType.php src/Application/GraphQl/Types/AuthPayloadType.php src/Application/GraphQl/Types/MutationType.php src/Application/GraphQl/Types/Types.php tests/Functional/LoginMutationTest.php
git commit -m "feat: add Json scalar, AuthPayload type, and login mutation"
```

---

## Task 6: TokenAuthentication middleware (TDD)

**Files:**
- Create: `src/Middleware/TokenAuthentication.php`, `tests/Functional/TokenAuthenticationTest.php`

**Interfaces:**
- Consumes: `ApiTokenService` (Task 3).
- Produces: `Middleware\TokenAuthentication implements MiddlewareInterface`. Constructor: `__construct(ApiTokenService $apiTokenService)`. Behavior: reads `Authorization: Bearer <token>`; if valid, sets `$_SESSION['user'] = $apiToken->getUser()` and calls the handler; if missing/invalid/expired, returns a `401` JSON response `{"error":"Unauthorized"}` without calling the handler.

- [ ] **Step 1: Write the failing test**

`tests/Functional/TokenAuthenticationTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Domain\Repositories\UsersRepository;
use Middleware\TokenAuthentication;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

final class TokenAuthenticationTest extends DatabaseTestCase
{
    private function handlerCapturingUser(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write('handled:' . ($_SESSION['user']?->getId() ?? 'none'));
                return $response;
            }
        };
    }

    public function test_missing_header_returns_401(): void
    {
        $middleware = new TokenAuthentication($this->container->get(ApiTokenService::class));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/graph-ql');

        $response = $middleware->process($request, $this->handlerCapturingUser());

        $this->assertSame(401, $response->getStatusCode());
    }

    public function test_valid_token_sets_session_user_and_calls_handler(): void
    {
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        if (count($users) === 0) {
            $this->markTestSkipped('No active users to test with.');
        }
        $user = $users[0];

        $raw = $this->container->get(ApiTokenService::class)
            ->createForUser($user, 'test', new DateTimeImmutable());

        $middleware = new TokenAuthentication($this->container->get(ApiTokenService::class));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/graph-ql')
            ->withHeader('Authorization', 'Bearer ' . $raw);

        $response = $middleware->process($request, $this->handlerCapturingUser());
        $response->getBody()->rewind();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('handled:' . $user->getId(), $response->getBody()->getContents());
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter TokenAuthenticationTest
```
Expected: FAIL — `Class "Middleware\TokenAuthentication" not found`.

- [ ] **Step 3: Implement the middleware**

`src/Middleware/TokenAuthentication.php`:
```php
<?php

declare(strict_types=1);

namespace Middleware;

use Application\Services\ApiTokenService;
use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response;

final class TokenAuthentication implements MiddlewareInterface
{
    public function __construct(private ApiTokenService $apiTokenService)
    {
    }

    public function process(Request $request, RequestHandler $handler): \Psr\Http\Message\ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');

        if (!str_starts_with($header, 'Bearer ')) {
            return $this->unauthorized();
        }

        $rawToken = substr($header, 7);
        $apiToken = $this->apiTokenService->resolveValidToken($rawToken, new DateTimeImmutable());

        if ($apiToken === null) {
            return $this->unauthorized();
        }

        // Make the token's user available to resolvers/actions that read $_SESSION['user'].
        $_SESSION['user'] = $apiToken->getUser();

        return $handler->handle($request);
    }

    private function unauthorized(): \Psr\Http\Message\ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['error' => 'Unauthorized']));
        return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter TokenAuthenticationTest
```
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add src/Middleware/TokenAuthentication.php tests/Functional/TokenAuthenticationTest.php
git commit -m "feat: add TokenAuthentication middleware with tests"
```

---

## Task 7: /api/graph-ql endpoint action + route wiring

**Files:**
- Create: `src/Application/Actions/Api/ApiGraphQl.php`
- Modify: `app/routes.php` (add `use` lines + the `/api` group)

**Interfaces:**
- Consumes: `AdminQueryType` (existing), `MutationType` (Task 5), the DI container (as GraphQL context), `TokenAuthentication` (Task 6).
- Produces: route `POST /api/graph-ql`. The action executes the combined schema with **no caching**, returns `application/json`.

- [ ] **Step 1: Implement the endpoint action**

`src/Application/Actions/Api/ApiGraphQl.php`:
```php
<?php

declare(strict_types=1);

namespace Application\Actions\Api;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ApiGraphQl
{
    public function __construct(private ContainerInterface $container)
    {
    }

    public function __invoke(Request $request, Response $response)
    {
        $input = json_decode($request->getBody()->__toString(), true);
        $query = $input['query'] ?? '';
        $variables = $input['variables'] ?? null;

        $schema = new Schema([
            'query' => new AdminQueryType(),
            'mutation' => new MutationType(),
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            $query,
            null,
            $this->container,
            $variables
        );

        $debug = $this->container->get('settings')['appMode'] === 'development'
            ? DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE
            : DebugFlag::NONE;

        $response->getBody()->write(json_encode($result->toArray($debug)));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

Note: unlike the existing `Admin\GraphQl`, this action reads a standard GraphQL POST body (`{ "query": "...", "variables": {...} }`) so the Flutter GraphQL client works out of the box, and it performs **no APCu caching**.

- [ ] **Step 2: Wire the route in `app/routes.php`**

Add `use` lines near the other action imports:
```php
use Application\Actions\Api\ApiGraphQl;
use Middleware\TokenAuthentication;
```
Add the group near the other `$app->group(...)` blocks (outside the `/admin` group):
```php
    $app->group('/api', function (RouteCollectorProxy $group) {
        $group->post('/graph-ql', ApiGraphQl::class);
    })
    ->add(new TokenAuthentication($container->get(Application\Services\ApiTokenService::class)));
```
Note: `login` is a mutation on the same endpoint, so it is also behind `TokenAuthentication` — which would block first-time login. To fix this, the `login` mutation must be reachable without a token. Handle it in Step 3.

- [ ] **Step 3: Exempt `login` by using a separate unauthenticated route for it**

Rather than parsing the query in middleware, add a dedicated unauthenticated login route that runs the same action (the schema still contains `login`; an unauthenticated caller can only usefully call `login` because every other resolver requires `$_SESSION['user']`, and the orders mutations additionally enforce roles in Task 8+). Update the group so only non-login traffic is guarded:

Replace the group from Step 2 with:
```php
    // Unauthenticated: login only. The schema is shared; other operations
    // fail without a session user / role, so this is safe.
    $app->post('/api/login', ApiGraphQl::class);

    $app->group('/api', function (RouteCollectorProxy $group) {
        $group->post('/graph-ql', ApiGraphQl::class);
    })
    ->add(new TokenAuthentication($container->get(Application\Services\ApiTokenService::class)));
```
The Flutter client sends the `login` mutation to `POST /api/login` (no token), and every other operation to `POST /api/graph-ql` (with token). Document this in the plan handoff so Plan 2 uses the right URLs.

- [ ] **Step 4: Manual end-to-end verification (login → authenticated query)**

Confirm login works against a real user. First pick an active user's email:
```bash
ddev exec php -r "require 'vendor/autoload.php'; \$s=require 'app/settings.php'; \$d=require 'app/dependencies.php'; \$b=new DI\ContainerBuilder(); \$s(\$b); \$d(\$b); \$c=\$b->build(); \$u=\$c->get(Domain\Repositories\UsersRepository::class)->findBy(['isActive'=>true])[0]; echo \$u->getEmailAddress().PHP_EOL;"
```
Then (using a known password for that user) run:
```bash
curl -s -X POST https://sop.ddev.site/api/login \
  -H 'Content-Type: application/json' \
  -d '{"query":"mutation($e:String!,$p:String!){login(emailAddress:$e,password:$p){token user{id fullName}}}","variables":{"e":"<EMAIL>","p":"<PASSWORD>"}}'
```
Expected: JSON with a non-null `data.login.token`. Copy the token, then verify an authenticated query:
```bash
curl -s -X POST https://sop.ddev.site/api/graph-ql \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer <TOKEN>' \
  -d '{"query":"{ activeUser { id fullName } activeOrders { id table { name } } }"}'
```
Expected: JSON with `data.activeUser` matching the logged-in user. Then verify a **missing** token is rejected:
```bash
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://sop.ddev.site/api/graph-ql \
  -H 'Content-Type: application/json' -d '{"query":"{ activeUser { id } }"}'
```
Expected: `401`.

- [ ] **Step 5: Commit**

```bash
git add src/Application/Actions/Api/ApiGraphQl.php app/routes.php
git commit -m "feat: add /api/login and token-guarded /api/graph-ql endpoint"
```

---

## Task 8: createOrder mutation

**Files:**
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Create: `tests/Functional/OrderMutationsTest.php`

**Interfaces:**
- Consumes: `Types::json()`, `Types::order()`, `RoleAuthorizer`, and the same repositories `CreateOrder` action uses (`MenuItemsRepository`, `OrdersRepository`, `EcrJobsRepository`, `ReservationsRepository`, `TablesRepository`, `UsersRepository`), all fetched from `$context`.
- Produces: mutation `createOrder(input: Json!): Order` — replicates `Application\Actions\OrdersApp\CreateOrder::__invoke` write logic verbatim, returns the persisted `Order` entity. `input` is the same JSON shape the web `POST /orders-app/create` receives.

- [ ] **Step 1: Write the failing test**

Add `tests/Functional/OrderMutationsTest.php`:
```php
<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use Application\GraphQl\Types\MutationType;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\TablesRepository;
use Domain\Repositories\UsersRepository;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use Tests\Support\DatabaseTestCase;

final class OrderMutationsTest extends DatabaseTestCase
{
    private function execute(string $query, array $vars = []): array
    {
        $schema = new Schema([
            'query' => new AdminQueryType(),
            'mutation' => new MutationType(),
        ]);
        return GraphQL::executeQuery($schema, $query, null, $this->container, $vars)->toArray();
    }

    private function loginAsWaiter(): void
    {
        // The mutations read $_SESSION['user']; set it to an active terminal/webmaster user.
        $users = $this->container->get(UsersRepository::class)->findBy(['isActive' => true]);
        foreach ($users as $user) {
            foreach ($user->getRoles() as $role) {
                if (in_array($role->getName(), ['terminal', 'webmaster'], true)) {
                    $_SESSION['user'] = $user;
                    return;
                }
            }
        }
        $this->markTestSkipped('No active terminal/webmaster user available.');
    }

    public function test_create_order_persists_and_returns_order(): void
    {
        $this->loginAsWaiter();

        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need at least one table and one active menu item.');
        }

        $input = [
            'table' => ['id' => $table->getId()],
            'reservationId' => null,
            'adults' => 2,
            'minors' => 0,
            'notes' => 'phpunit test order',
            'orderEntries' => [[
                'menuItem' => ['id' => $menuItem->getId()],
                'quantity' => 1,
                'family' => 1,
                'timing' => 1,
                'notes' => '',
                'weight' => 0,
                'orderEntryExtras' => [],
            ]],
        ];

        $result = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id status adults } }',
            ['i' => $input]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame('OPEN', $result['data']['createOrder']['status']);
        $this->assertSame(2, $result['data']['createOrder']['adults']);
    }

    public function test_create_order_without_authorized_user_errors(): void
    {
        $_SESSION = []; // no user

        $result = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => ['table' => ['id' => 1], 'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '', 'orderEntries' => []]]
        );

        $this->assertNull($result['data']['createOrder'] ?? null);
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: FAIL — unknown field `createOrder` on type `Mutation`.

- [ ] **Step 3: Add the `createOrder` field to `MutationType`**

Add to the `fields` array in `MutationType`:
```php
                'createOrder' => [
                    'type' => Types::order(),
                    'args' => [
                        'input' => Type::nonNull(Types::json()),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $requestData = $args['input'];

                        $waiter = $context->get(\Domain\Repositories\UsersRepository::class)
                            ->find($_SESSION['user']->getId());
                        $table = $context->get(\Domain\Repositories\TablesRepository::class)
                            ->find($requestData['table']['id']);
                        $reservation = null;
                        if (($requestData['reservationId'] ?? null) !== null) {
                            $reservation = $context->get(\Domain\Repositories\ReservationsRepository::class)
                                ->find($requestData['reservationId']);
                        }

                        $order = new \Domain\Entities\Order();
                        $order->setUuid(\Ramsey\Uuid\Uuid::uuid4()->toString());
                        $order->setStatus('OPEN');
                        $order->setTable($table);
                        $order->setAdults((int) $requestData['adults']);
                        $order->setMinors((int) $requestData['minors']);
                        $order->setCreatedAt(new \DateTimeImmutable());
                        $order->setWaiter($waiter);
                        $order->setEmployee(null);
                        $order->setReservation($reservation);
                        $order->setPaidAt(null);

                        $orderEntryGroup = new \Domain\Entities\OrderEntryGroup();
                        $orderEntryGroup->setCreatedAt(new \DateTimeImmutable());
                        $orderEntryGroup->setNotes($requestData['notes']);
                        $orderEntryGroup->setOrder($order);

                        $orderEntries = [];
                        foreach ($requestData['orderEntries'] as $entry) {
                            $menuItem = $context->get(\Domain\Repositories\MenuItemsRepository::class)
                                ->find($entry['menuItem']['id']);

                            if ($menuItem->getTrackAvailableQuantity()) {
                                $menuItem->setAvailableQuantity(
                                    $menuItem->getAvailableQuantity() - (int) $entry['quantity']
                                );
                                $context->get(\Domain\Repositories\MenuItemsRepository::class)->persist($menuItem);
                                if (function_exists('apcu_clear_cache')) {
                                    apcu_clear_cache();
                                }
                            }

                            $orderEntry = new \Domain\Entities\OrderEntry();
                            $orderEntry->setDiscount(0);
                            $orderEntry->setOrder($order);
                            $orderEntry->setMenuItem($menuItem);
                            $orderEntry->setMenuItemPrice($menuItem->getPrice());
                            $orderEntry->setQuantity((int) $entry['quantity']);
                            $orderEntry->setFamily((int) $entry['family']);
                            $orderEntry->setTiming((int) $entry['timing']);
                            $orderEntry->setNotes($entry['notes']);
                            $orderEntry->setIsPaid(false);
                            $orderEntry->setOrderEntryGroup($orderEntryGroup);

                            if ($menuItem->getPriceUnit() === 'kg') {
                                $orderEntry->setWeight((int) $entry['weight']);
                            } else {
                                $orderEntry->setWeight(null);
                            }

                            $orderEntryExtras = [];
                            foreach ($entry['orderEntryExtras'] as $extra) {
                                $orderEntryExtra = new \Domain\Entities\OrderEntryExtra();
                                $orderEntryExtra->setName($extra['name']);
                                $orderEntryExtra->setPrice((float) $extra['price']);
                                $orderEntryExtra->setOrderEntry($orderEntry);
                                $orderEntryExtras[] = $orderEntryExtra;
                            }
                            $orderEntry->setOrderEntryExtras($orderEntryExtras);

                            $orderEntries[] = $orderEntry;
                        }
                        $order->setOrderEntries($orderEntries);
                        $order->setOrderEntryGroups([$orderEntryGroup]);

                        $context->get(\Domain\Repositories\OrdersRepository::class)->persist($order);

                        $ecrJob = new \Domain\Entities\EcrJob();
                        $ecrJob->setOrder($order);
                        $ecrJob->setStatus('pending');
                        $ecrJob->setAttempts(0);
                        $ecrJob->setCreatedAt(new \DateTimeImmutable());
                        $context->get(\Domain\Repositories\EcrJobsRepository::class)->persist($ecrJob);

                        return $order;
                    },
                ],
```

- [ ] **Step 4: Add the shared `assertOrdersRole` helper to `MutationType`**

Add this private method to the `MutationType` class (below the constructor):
```php
    private function assertOrdersRole($context): void
    {
        $user = $_SESSION['user'] ?? null;
        if ($user === null) {
            throw new \GraphQL\Error\Error('Unauthorized.');
        }
        $authorizer = new \Application\Services\RoleAuthorizer();
        if (!$authorizer->hasAnyRole($user, \Application\Services\RoleAuthorizer::ORDERS_ROLES)) {
            throw new \GraphQL\Error\Error('Forbidden: requires terminal or webmaster role.');
        }
    }
```
Note: the `resolve` closures reference `$this->assertOrdersRole(...)`. `ObjectType` field closures are bound to the type instance by graphql-php, so `$this` is the `MutationType`. If your graphql-php version does not bind `$this`, convert `assertOrdersRole` to a `private static` method and call it as `self::assertOrdersRole(...)`; verify by running the test in Step 5.

- [ ] **Step 5: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: PASS (2 tests). The created order is rolled back by `DatabaseTestCase::tearDown`.

- [ ] **Step 6: Commit**

```bash
git add src/Application/GraphQl/Types/MutationType.php tests/Functional/OrderMutationsTest.php
git commit -m "feat: add createOrder mutation with tests"
```

---

## Task 9: updateOrder mutation

**Files:**
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Modify: `tests/Functional/OrderMutationsTest.php` (add test)

**Interfaces:**
- Consumes: `Types::json()`, `Types::order()`, repositories used by `UpdateOrder` (`MenuItemsRepository`, `OrdersRepository`, `OrderEntriesRepository`, `OrderEntryCancellationsRepository`, `OrderEntryGroupsRepository`, `TablesRepository`), `RoleAuthorizer`.
- Produces: mutation `updateOrder(input: Json!): Order`. `input` mirrors the web `POST /orders-app/update` body: `{ order: {...}, newOrderEntryGroup: {...} }`. Returns the updated `Order`.

- [ ] **Step 1: Write the failing test**

Add to `OrderMutationsTest`:
```php
    public function test_update_order_changes_cover_counts(): void
    {
        $this->loginAsWaiter();

        // Reuse createOrder to make a fresh order to update (kept inside the test transaction).
        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need a table and an active menu item.');
        }

        $created = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => [
                'table' => ['id' => $table->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $orderId = $created['data']['createOrder']['id'];

        $result = $this->execute(
            'mutation($i: Json!) { updateOrder(input: $i) { id adults minors } }',
            ['i' => [
                'order' => [
                    'id' => $orderId,
                    'table' => ['id' => $table->getId()],
                    'adults' => 4,
                    'minors' => 2,
                    'orderEntryGroups' => [],
                ],
                'newOrderEntryGroup' => ['notes' => '', 'orderEntries' => []],
            ]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame(4, $result['data']['updateOrder']['adults']);
        $this->assertSame(2, $result['data']['updateOrder']['minors']);
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: FAIL — unknown field `updateOrder`.

- [ ] **Step 3: Add the `updateOrder` field to `MutationType`**

Add to the `fields` array:
```php
                'updateOrder' => [
                    'type' => Types::order(),
                    'args' => [
                        'input' => Type::nonNull(Types::json()),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $requestData = $args['input'];

                        $table = $context->get(\Domain\Repositories\TablesRepository::class)
                            ->find($requestData['order']['table']['id']);
                        $order = $context->get(\Domain\Repositories\OrdersRepository::class)
                            ->find($requestData['order']['id']);

                        $order->setTable($table);
                        $order->setAdults((int) $requestData['order']['adults']);
                        $order->setMinors((int) $requestData['order']['minors']);

                        if (count($requestData['newOrderEntryGroup']['orderEntries']) > 0) {
                            $orderEntryGroup = new \Domain\Entities\OrderEntryGroup();
                            $orderEntryGroup->setCreatedAt(new \DateTimeImmutable());
                            $orderEntryGroup->setNotes($requestData['newOrderEntryGroup']['notes']);
                            $orderEntryGroup->setOrder($order);
                            $context->get(\Domain\Repositories\OrderEntryGroupsRepository::class)->persist($orderEntryGroup);

                            foreach ($requestData['newOrderEntryGroup']['orderEntries'] as $entry) {
                                $menuItem = $context->get(\Domain\Repositories\MenuItemsRepository::class)
                                    ->find($entry['menuItem']['id']);

                                if ($menuItem->getTrackAvailableQuantity()) {
                                    $menuItem->setAvailableQuantity(
                                        $menuItem->getAvailableQuantity() - (int) $entry['quantity']
                                    );
                                    $context->get(\Domain\Repositories\MenuItemsRepository::class)->persist($menuItem);
                                    if (function_exists('apcu_clear_cache')) {
                                        apcu_clear_cache();
                                    }
                                }

                                $orderEntry = new \Domain\Entities\OrderEntry();
                                $orderEntry->setMenuItem($menuItem);
                                $orderEntry->setMenuItemPrice($menuItem->getPrice());
                                $orderEntry->setQuantity((int) $entry['quantity']);
                                $orderEntry->setIsPaid(false);
                                if ($menuItem->getPriceUnit() === 'kg') {
                                    $orderEntry->setWeight((int) $entry['weight']);
                                } else {
                                    $orderEntry->setWeight(null);
                                }
                                $orderEntry->setDiscount((int) $entry['discount']);
                                $orderEntry->setOrder($order);
                                $orderEntry->setFamily((int) $entry['family']);
                                $orderEntry->setTiming((int) $entry['timing']);
                                $orderEntry->setNotes($entry['notes']);

                                $orderEntryExtras = [];
                                foreach ($entry['orderEntryExtras'] as $extra) {
                                    $orderEntryExtra = new \Domain\Entities\OrderEntryExtra();
                                    $orderEntryExtra->setName($extra['name']);
                                    $orderEntryExtra->setPrice((float) $extra['price']);
                                    $orderEntryExtra->setOrderEntry($orderEntry);
                                    $orderEntryExtras[] = $orderEntryExtra;
                                }
                                $orderEntry->setOrderEntryExtras($orderEntryExtras);
                                $orderEntry->setOrderEntryGroup($orderEntryGroup);

                                $context->get(\Domain\Repositories\OrderEntriesRepository::class)->persist($orderEntry);
                            }
                        }

                        foreach ($requestData['order']['orderEntryGroups'] as $group) {
                            foreach ($group['orderEntries'] as $entry) {
                                $orderEntry = $context->get(\Domain\Repositories\OrderEntriesRepository::class)
                                    ->find($entry['id']);
                                $orderEntry->setQuantity((int) $entry['quantity']);
                                $orderEntry->setDiscount((float) $entry['discount']);
                                $orderEntry->setDiscountReason($entry['discountReason']);
                                $context->get(\Domain\Repositories\OrderEntriesRepository::class)->persist($orderEntry);

                                foreach ($entry['orderEntryCancellations'] as $entryCancellation) {
                                    if (!isset($entryCancellation['id'])) {
                                        $cancellation = new \Domain\Entities\OrderEntryCancellation();
                                        $cancellation->setCreatedAt(new \DateTimeImmutable());
                                        $cancellation->setCancellationReason($entryCancellation['cancellationReason']);
                                        $cancellation->setOrderEntry($orderEntry);
                                        $context->get(\Domain\Repositories\OrderEntryCancellationsRepository::class)->persist($cancellation);
                                    }
                                }
                            }
                        }

                        $context->get(\Domain\Repositories\OrdersRepository::class)->persist($order);

                        return $order;
                    },
                ],
```

- [ ] **Step 4: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: PASS (all `OrderMutationsTest` tests).

- [ ] **Step 5: Commit**

```bash
git add src/Application/GraphQl/Types/MutationType.php tests/Functional/OrderMutationsTest.php
git commit -m "feat: add updateOrder mutation with tests"
```

---

## Task 10: transferOrderEntry mutation

**Files:**
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Modify: `tests/Functional/OrderMutationsTest.php` (add test)

**Interfaces:**
- Consumes: `Types::json()`, `Types::order()`, `OrderEntriesRepository`, `OrderEntryGroupsRepository`, `OrdersRepository`, `RoleAuthorizer`.
- Produces: mutation `transferOrderEntry(input: Json!): Order` — mirrors `POST /orders-app/transfer-entry` body `{ orderEntryId, targetOrderId }`; returns the **target** `Order`.

- [ ] **Step 1: Write the failing test**

Add to `OrderMutationsTest`:
```php
    public function test_transfer_order_entry_moves_entry_to_target_order(): void
    {
        $this->loginAsWaiter();

        $tables = $this->container->get(TablesRepository::class)->findAll();
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if (count($tables) < 2 || $menuItem === null) {
            $this->markTestSkipped('Need two tables and an active menu item.');
        }

        // Source order with one entry.
        $source = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id orderEntries { id } } }',
            ['i' => [
                'table' => ['id' => $tables[0]->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $entryId = $source['data']['createOrder']['orderEntries'][0]['id'];

        // Target order (empty).
        $target = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id } }',
            ['i' => [
                'table' => ['id' => $tables[1]->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [],
            ]]
        );
        $targetId = $target['data']['createOrder']['id'];

        $result = $this->execute(
            'mutation($i: Json!) { transferOrderEntry(input: $i) { id } }',
            ['i' => ['orderEntryId' => $entryId, 'targetOrderId' => $targetId]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertSame((string) $targetId, (string) $result['data']['transferOrderEntry']['id']);
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: FAIL — unknown field `transferOrderEntry`.

- [ ] **Step 3: Add the `transferOrderEntry` field to `MutationType`**

```php
                'transferOrderEntry' => [
                    'type' => Types::order(),
                    'args' => [
                        'input' => Type::nonNull(Types::json()),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $requestData = $args['input'];

                        $orderEntry = $context->get(\Domain\Repositories\OrderEntriesRepository::class)
                            ->find($requestData['orderEntryId']);
                        $sourceOrder = $orderEntry->getOrder();
                        $targetOrder = $context->get(\Domain\Repositories\OrdersRepository::class)
                            ->find($requestData['targetOrderId']);

                        $sourceTableName = $sourceOrder->getTable()
                            ? $sourceOrder->getTable()->getName()
                            : 'take-out';

                        $orderEntryGroup = new \Domain\Entities\OrderEntryGroup();
                        $orderEntryGroup->setCreatedAt(new \DateTimeImmutable());
                        $orderEntryGroup->setNotes('Μεταφορά από τραπέζι ' . $sourceTableName);
                        $orderEntryGroup->setOrder($targetOrder);
                        $context->get(\Domain\Repositories\OrderEntryGroupsRepository::class)->persist($orderEntryGroup);

                        $orderEntry->setOrder($targetOrder);
                        $orderEntry->setOrderEntryGroup($orderEntryGroup);
                        $context->get(\Domain\Repositories\OrderEntriesRepository::class)->persist($orderEntry);

                        return $targetOrder;
                    },
                ],
```

- [ ] **Step 4: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Application/GraphQl/Types/MutationType.php tests/Functional/OrderMutationsTest.php
git commit -m "feat: add transferOrderEntry mutation with tests"
```

---

## Task 11: processPayment mutation

**Files:**
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Modify: `tests/Functional/OrderMutationsTest.php` (add test)

**Interfaces:**
- Consumes: `Types::json()`, `Types::order()`, `OrdersRepository`, `OrderEntriesRepository`, `RoleAuthorizer`.
- Produces: mutation `processPayment(input: Json!): Order` — mirrors `POST /orders-app/payment` body `{ orderId, orderEntries: [{id}, ...] }`; marks those entries paid, sets the order `PAID` + `paidAt` if fully paid (using `Order::IsPaid()`), returns the `Order`.

- [ ] **Step 1: Write the failing test**

Add to `OrderMutationsTest`:
```php
    public function test_process_payment_marks_entries_paid(): void
    {
        $this->loginAsWaiter();

        $table = $this->container->get(TablesRepository::class)->findAll()[0] ?? null;
        $menuItem = $this->container->get(MenuItemsRepository::class)->findOneBy(['isActive' => true]);
        if ($table === null || $menuItem === null) {
            $this->markTestSkipped('Need a table and an active menu item.');
        }

        $created = $this->execute(
            'mutation($i: Json!) { createOrder(input: $i) { id orderEntries { id isPaid } } }',
            ['i' => [
                'table' => ['id' => $table->getId()],
                'reservationId' => null, 'adults' => 1, 'minors' => 0, 'notes' => '',
                'orderEntries' => [[
                    'menuItem' => ['id' => $menuItem->getId()],
                    'quantity' => 1, 'family' => 1, 'timing' => 1, 'notes' => '', 'weight' => 0,
                    'orderEntryExtras' => [],
                ]],
            ]]
        );
        $orderId = $created['data']['createOrder']['id'];
        $entryId = $created['data']['createOrder']['orderEntries'][0]['id'];

        $result = $this->execute(
            'mutation($i: Json!) { processPayment(input: $i) { id status } }',
            ['i' => ['orderId' => $orderId, 'orderEntries' => [['id' => $entryId]]]]
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        // Single entry, now paid → the order should be PAID.
        $this->assertSame('PAID', $result['data']['processPayment']['status']);
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: FAIL — unknown field `processPayment`.

- [ ] **Step 3: Add the `processPayment` field to `MutationType`**

```php
                'processPayment' => [
                    'type' => Types::order(),
                    'args' => [
                        'input' => Type::nonNull(Types::json()),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $requestData = $args['input'];

                        $order = $context->get(\Domain\Repositories\OrdersRepository::class)
                            ->find($requestData['orderId']);

                        foreach ($requestData['orderEntries'] as $entry) {
                            $orderEntry = $context->get(\Domain\Repositories\OrderEntriesRepository::class)
                                ->find($entry['id']);
                            $orderEntry->setIsPaid(true);
                            $context->get(\Domain\Repositories\OrderEntriesRepository::class)->persist($orderEntry);
                        }

                        if ($order->IsPaid()) {
                            $order->setStatus('PAID');
                            $order->setPaidAt(new \DateTimeImmutable());
                            $context->get(\Domain\Repositories\OrdersRepository::class)->persist($order);
                        }

                        return $order;
                    },
                ],
```

- [ ] **Step 4: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Application/GraphQl/Types/MutationType.php tests/Functional/OrderMutationsTest.php
git commit -m "feat: add processPayment mutation with tests"
```

---

## Task 12: createPrintJob mutation

**Files:**
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Modify: `tests/Functional/OrderMutationsTest.php` (add test)

**Interfaces:**
- Consumes: `PrintJobsRepository`, `PrintJobStatus` enum, `RoleAuthorizer`.
- Produces: mutation `createPrintJob(printer: String!, xml: String!): Boolean` — creates a pending `PrintJob` with the given printer name + ePOS XML (mirrors `POST /admin/print-jobs/create`), returns `true`.

- [ ] **Step 1: Write the failing test**

Add to `OrderMutationsTest`:
```php
    public function test_create_print_job_returns_true_and_persists(): void
    {
        $this->loginAsWaiter();

        $before = count($this->container->get(\Domain\Repositories\PrintJobsRepository::class)->findAll());

        $result = $this->execute(
            'mutation($p: String!, $x: String!) { createPrintJob(printer: $p, xml: $x) }',
            ['p' => 'Test Printer', 'x' => '<epos-print/>']
        );

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertTrue($result['data']['createPrintJob']);

        $after = count($this->container->get(\Domain\Repositories\PrintJobsRepository::class)->findAll());
        $this->assertSame($before + 1, $after);
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter OrderMutationsTest
```
Expected: FAIL — unknown field `createPrintJob`.

- [ ] **Step 3: Add the `createPrintJob` field to `MutationType`**

```php
                'createPrintJob' => [
                    'type' => Type::boolean(),
                    'args' => [
                        'printer' => Type::nonNull(Type::string()),
                        'xml' => Type::nonNull(Type::string()),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $printJob = new \Domain\Entities\PrintJob();
                        $printJob->setPrinter($args['printer']);
                        $printJob->setXml($args['xml']);
                        $printJob->setStatus(\Domain\Enums\PrintJobStatus::pending);
                        $printJob->setCreatedAt(new \DateTimeImmutable());

                        $context->get(\Domain\Repositories\PrintJobsRepository::class)->persist($printJob);

                        return true;
                    },
                ],
```

- [ ] **Step 4: Run the full functional + unit suites**

Run:
```bash
ddev exec vendor/bin/phpunit
```
Expected: all unit and functional tests PASS.

- [ ] **Step 5: Manual end-to-end print verification**

With a token from Task 7, enqueue a job and confirm it appears pending:
```bash
curl -s -X POST https://sop.ddev.site/api/graph-ql \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer <TOKEN>' \
  -d '{"query":"mutation($p:String!,$x:String!){createPrintJob(printer:$p,xml:$x)}","variables":{"p":"<REAL_PRINTER_NAME>","x":"<epos-print/>"}}'
```
Expected: `{"data":{"createPrintJob":true}}`. Confirm the job is visible in the existing admin print-jobs page (`/admin/print-jobs`) as pending, proving the app feeds the same queue the web app uses.

- [ ] **Step 6: Commit**

```bash
git add src/Application/GraphQl/Types/MutationType.php tests/Functional/OrderMutationsTest.php
git commit -m "feat: add createPrintJob mutation with tests"
```

---

## Task 13: logout mutation

**Files:**
- Modify: `src/Middleware/TokenAuthentication.php` (stash the current token in the session)
- Modify: `src/Application/GraphQl/Types/MutationType.php` (add field)
- Modify: `tests/Functional/TokenAuthenticationTest.php` (add test)

**Interfaces:**
- Consumes: `ApiTokenService::revoke` (Task 3), the current `ApiToken` made available by the middleware via `$_SESSION['apiToken']`.
- Produces: mutation `logout: Boolean` — revokes (deletes) the current request's token, returns `true`; if there is no current token, returns `false`.

- [ ] **Step 1: Write the failing test**

Add to `tests/Functional/TokenAuthenticationTest.php`:
```php
    public function test_logout_revokes_current_token(): void
    {
        $users = $this->container->get(\Domain\Repositories\UsersRepository::class)->findBy(['isActive' => true]);
        if (count($users) === 0) {
            $this->markTestSkipped('No active users to test with.');
        }
        $user = $users[0];

        $tokenService = $this->container->get(\Application\Services\ApiTokenService::class);
        $raw = $tokenService->createForUser($user, 'test', new \DateTimeImmutable());

        // Simulate what the middleware does for a valid token.
        $_SESSION['user'] = $user;
        $_SESSION['apiToken'] = $tokenService->resolveValidToken($raw, new \DateTimeImmutable());

        $schema = new \GraphQL\Type\Schema([
            'query' => new \Application\GraphQl\Types\AdminQueryType(),
            'mutation' => new \Application\GraphQl\Types\MutationType(),
        ]);
        $result = \GraphQL\GraphQL::executeQuery($schema, 'mutation { logout }', null, $this->container)->toArray();

        $this->assertArrayNotHasKey('errors', $result, json_encode($result));
        $this->assertTrue($result['data']['logout']);
        // Token no longer resolves.
        $this->assertNull($tokenService->resolveValidToken($raw, new \DateTimeImmutable()));
    }
```

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter TokenAuthenticationTest
```
Expected: FAIL — unknown field `logout`.

- [ ] **Step 3: Make the middleware stash the current token**

In `src/Middleware/TokenAuthentication.php`, after setting `$_SESSION['user']`, add the token too:
```php
        // Make the token's user available to resolvers/actions that read $_SESSION['user'].
        $_SESSION['user'] = $apiToken->getUser();
        $_SESSION['apiToken'] = $apiToken;
```

- [ ] **Step 4: Add the `logout` field to `MutationType`**

```php
                'logout' => [
                    'type' => Type::boolean(),
                    'resolve' => function ($root, $args, $context, $info) {
                        $apiToken = $_SESSION['apiToken'] ?? null;
                        if ($apiToken === null) {
                            return false;
                        }
                        $context->get(\Application\Services\ApiTokenService::class)->revoke($apiToken);
                        unset($_SESSION['apiToken'], $_SESSION['user']);
                        return true;
                    },
                ],
```

- [ ] **Step 5: Run the test to verify it passes**

Run:
```bash
ddev exec vendor/bin/phpunit --testsuite functional --filter TokenAuthenticationTest
```
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add src/Middleware/TokenAuthentication.php src/Application/GraphQl/Types/MutationType.php tests/Functional/TokenAuthenticationTest.php
git commit -m "feat: add logout mutation that revokes the current token"
```

---

## Post-implementation verification

- [ ] **Confirm the web orders app is untouched and still works.** Run:
```bash
git diff --stat 5c429b3..HEAD -- src/templates/orders_app src/Application/Actions/OrdersApp src/Application/Actions/Admin/GraphQl.php src/Application/Actions/Admin/CreatePrintJob.php
```
Expected: **no output** (none of these files changed). Then load `https://sop.ddev.site/orders-app/` in a browser and create a test order to confirm the web app is unaffected.

- [ ] **Confirm both clients share data.** Create an order via the API (`createOrder`), then confirm it appears in the web order list (`/orders-app/`), and vice versa.

- [ ] **Run the whole suite once more:** `ddev exec vendor/bin/phpunit` → all green.

---

## Handoff to Plan 2 (Flutter app)

The Flutter plan will consume this API. Key facts it needs:
- **Login:** `POST https://<host>/api/login`, body `{ "query": "mutation($e:String!,$p:String!,$d:String){ login(emailAddress:$e,password:$p,deviceName:$d){ token user{ id fullName } } }", "variables": {...} }`. No auth header.
- **All other operations:** `POST https://<host>/api/graph-ql` with header `Authorization: Bearer <token>`.
- **Reads (existing queries):** `menuSections(menu:)`/`activeMenuItems`, `tables`, `printers`, `activeOrders`, `activeUser`, `order(id:)`.
- **Writes (new mutations):** `createOrder(input: Json!)`, `updateOrder(input: Json!)`, `transferOrderEntry(input: Json!)`, `processPayment(input: Json!)`, `createPrintJob(printer:, xml:)`. The `Json` inputs use the exact shapes shown in this plan's tests (which mirror the current web POST bodies).
- **Logout:** `logout` mutation on `/api/graph-ql` (with the Bearer token) revokes that token server-side; the app then clears secure storage.
- **401** means the token is invalid/expired → re-login.
- **Printing:** the app renders the ePOS-Print XML on-device (Plan 2) and submits it via `createPrintJob`; the server queue + Server Direct Print do the rest, unchanged.
