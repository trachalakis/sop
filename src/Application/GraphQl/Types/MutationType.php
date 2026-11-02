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

                        $authorizer = new \Application\Services\RoleAuthorizer();
                        if (!$authorizer->hasAnyRole($user, \Application\Services\RoleAuthorizer::ORDERS_ROLES)) {
                            throw new Error('This account is not permitted to use the orders app.');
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
                'createPrintJob' => [
                    'type' => Type::boolean(),
                    'args' => [
                        'printer' => Type::nonNull(Type::string()),
                        'xml' => Type::nonNull(Type::string()),
                        // Optional on purpose: the iOS app calls without it (spec 2026-11-02-print-queue-page claim 7).
                        'title' => Type::string(),
                    ],
                    'resolve' => function ($root, $args, $context, $info) {
                        $this->assertOrdersRole($context);

                        $context->get(\Domain\Services\PrintJobCreator::class)->create(
                            $args['printer'],
                            $args['xml'],
                            $args['title'] ?? null,
                            new \DateTimeImmutable()
                        );

                        return true;
                    },
                ],
                'logout' => [
                    'type' => Type::boolean(),
                    'resolve' => function ($root, $args, $context, $info) {
                        $apiToken = $_SESSION['apiToken'] ?? null;
                        if ($apiToken === null) {
                            return false;
                        }
                        $context->get(ApiTokenService::class)->revoke($apiToken);
                        unset($_SESSION['apiToken'], $_SESSION['user']);
                        return true;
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
