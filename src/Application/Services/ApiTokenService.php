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
