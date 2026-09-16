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
            ],
        ]);
    }

    private function assertOrdersRole($context): void
    {
        $user = $_SESSION['user'] ?? null;
        if ($user === null) {
            throw new Error('Unauthorized.');
        }
        $authorizer = new \Application\Services\RoleAuthorizer();
        if (!$authorizer->hasAnyRole($user, \Application\Services\RoleAuthorizer::ORDERS_ROLES)) {
            throw new Error('Forbidden: requires terminal or webmaster role.');
        }
    }
}
