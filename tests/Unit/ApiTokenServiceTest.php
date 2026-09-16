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
