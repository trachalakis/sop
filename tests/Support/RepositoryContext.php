<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Menu;
use Domain\Entities\MenuItem;
use Domain\Entities\MenuSection;
use Domain\Entities\Order;
use Domain\Entities\Printer;
use Domain\Entities\Table;
use Domain\Entities\User;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\TablesRepository;
use Domain\Repositories\UsersRepository;
use Psr\Container\ContainerInterface;

/**
 * The `$context` a GraphQL resolver is handed (it only ever calls `->get(SomeRepository::class)`), serving those
 * repositories from ONE given EntityManager.
 *
 * It exists so a query can run against QueryLog's recording EntityManager: the application container binds its
 * repositories to its own, and a copy of the query run through that one would count nothing. Only the repositories
 * the floor's queries reach are listed; asking for another is an error rather than a silent wrong EntityManager.
 */
final class RepositoryContext implements ContainerInterface
{
    private const ENTITIES = [
        MenuItemsRepository::class => MenuItem::class,
        MenuSectionsRepository::class => MenuSection::class,
        MenusRepository::class => Menu::class,
        OrdersRepository::class => Order::class,
        PrintersRepository::class => Printer::class,
        TablesRepository::class => Table::class,
        UsersRepository::class => User::class,
    ];

    public function __construct(private EntityManager $em)
    {
    }

    public function get(string $id): mixed
    {
        if (!isset(self::ENTITIES[$id])) {
            throw new \LogicException($id . ' is not served by RepositoryContext; add it if a floor query now reaches it');
        }

        return $this->em->getRepository(self::ENTITIES[$id]);
    }

    public function has(string $id): bool
    {
        return isset(self::ENTITIES[$id]);
    }
}
