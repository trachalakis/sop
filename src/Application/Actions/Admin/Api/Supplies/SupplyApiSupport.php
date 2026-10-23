<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Doctrine\ORM\EntityManager;
use Domain\Entities\Supplier;
use Domain\Entities\SupplyGroup;
use Domain\Enums\SupplyUnit;
use Domain\Repositories\SuppliersRepository;
use Domain\Repositories\SuppliesRepository;
use Domain\Repositories\SupplyGroupsRepository;

/** Lookups and the flush+cache-clear step shared by the supplies API actions. */
final class SupplyApiSupport
{
    public function __construct(
        private SuppliesRepository $supplies,
        private SuppliersRepository $suppliers,
        private SupplyGroupsRepository $groups,
        private EntityManager $em
    ) {
    }

    public function supplies(): SuppliesRepository
    {
        return $this->supplies;
    }

    public function suppliers(): SuppliersRepository
    {
        return $this->suppliers;
    }

    public function groups(): SupplyGroupsRepository
    {
        return $this->groups;
    }

    /** @return array<int, array{id: string, label: string}> */
    public function units(): array
    {
        $units = [];
        foreach (SupplyUnit::labels() as $id => $label) {
            $units[] = ['id' => $id, 'label' => $label];
        }
        return $units;
    }

    /** @return array<int, SupplyGroup> keyed by id */
    public function groupsById(): array
    {
        $byId = [];
        foreach ($this->groups->findAll() as $group) {
            $byId[$group->getId()] = $group;
        }
        return $byId;
    }

    /**
     * @param int[] $ids
     * @return array<int, Supplier>|null keyed by id; null when any id is not a supplier
     */
    public function suppliersById(array $ids): ?array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $byId = [];
        foreach ($this->suppliers->findBy(['id' => $ids]) as $supplier) {
            $byId[$supplier->getId()] = $supplier;
        }
        return count($byId) === count($ids) ? $byId : null;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    public function flush(): void
    {
        $this->em->flush();
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
