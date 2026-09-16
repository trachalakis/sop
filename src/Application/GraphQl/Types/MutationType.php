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
