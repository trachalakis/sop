<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\Api\Supplies\CreateGroup;
use Application\Actions\Admin\Api\Supplies\DeleteGroup;
use Application\Actions\Admin\Api\Supplies\SortGroups;
use Application\Actions\Admin\Api\Supplies\UpdateGroup;
use Domain\Entities\SupplyGroup;
use Tests\Support\ApiTestCase;

final class SupplyGroupsApiTest extends ApiTestCase
{
    private function create(string $name): array
    {
        $response = $this->call(CreateGroup::class, 'POST', '/admin/api/supply-groups', ['name' => $name]);
        $this->assertSame(201, $response->getStatusCode());
        return $this->json($response)['group'];
    }

    public function test_create_rename_and_conflict(): void
    {
        $maxBefore = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(position), 0) FROM supply_groups');
        $a = $this->create($this->unique('Α'));
        $b = $this->create($this->unique('Β'));
        $this->assertSame($maxBefore + 1, $a['position']);
        $this->assertSame($maxBefore + 2, $b['position']);
        $this->assertSame(0, $a['count']);

        $conflict = $this->call(CreateGroup::class, 'POST', '/admin/api/supply-groups', ['name' => '  ' . $a['name'] . ' ']);
        $this->assertSame(409, $conflict->getStatusCode());
        $this->assertArrayHasKey('name', $this->json($conflict)['error']['fields']);

        $renamed = $this->call(UpdateGroup::class, 'PUT', '/admin/api/supply-groups/' . $b['id'], ['name' => $a['name']], ['id' => (string) $b['id']]);
        $this->assertSame(409, $renamed->getStatusCode());
        $this->assertSame('conflict', $this->json($renamed)['error']['code']);
        $this->assertArrayHasKey('name', $this->json($renamed)['error']['fields']);

        $same = $this->call(UpdateGroup::class, 'PUT', '/admin/api/supply-groups/' . $b['id'], ['name' => $b['name']], ['id' => (string) $b['id']]);
        $this->assertSame(200, $same->getStatusCode());

        $newName = $this->unique('Γ');
        $ok = $this->call(UpdateGroup::class, 'PUT', '/admin/api/supply-groups/' . $b['id'], ['name' => $newName], ['id' => (string) $b['id']]);
        $this->assertSame(200, $ok->getStatusCode());
        $group = $this->json($ok)['group'];
        $this->assertSame($newName, $group['name']);
        $this->assertSame($b['id'], $group['id']);
        $this->assertSame($b['position'], $group['position']);

        $missing = $this->call(UpdateGroup::class, 'PUT', '/admin/api/supply-groups/0', ['name' => 'x'], ['id' => '0']);
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function test_name_must_be_a_non_blank_string(): void
    {
        foreach ([['name' => '   '], ['name' => ''], [], ['name' => 123], ['name' => true], ['name' => str_repeat('x', 129)]] as $body) {
            $response = $this->call(CreateGroup::class, 'POST', '/admin/api/supply-groups', $body);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body));
            $this->assertArrayHasKey('name', $this->json($response)['error']['fields']);
        }
        $group = $this->create($this->unique('Δ'));
        foreach ([['name' => ''], ['name' => 5], ['name' => null], []] as $body) {
            $response = $this->call(UpdateGroup::class, 'PUT', '/admin/api/supply-groups/' . $group['id'], $body, ['id' => (string) $group['id']]);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body));
        }
    }

    public function test_delete_gate(): void
    {
        $used = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Used'), 90);
        SupplyEntitiesTest::makeSupply($this->em, $used, $this->unique('Supply'));
        $empty = SupplyEntitiesTest::makeGroup($this->em, $this->unique('Empty'), 91);
        $this->em->flush();
        [$usedId, $emptyId] = [$used->getId(), $empty->getId()];

        $blocked = $this->call(DeleteGroup::class, 'DELETE', '/admin/api/supply-groups/' . $usedId, null, ['id' => (string) $usedId]);
        $this->assertSame(409, $blocked->getStatusCode());
        $this->assertSame('Η κατηγορία έχει προμήθειες — μετακινήστε ή διαγράψτε τες πρώτα', $this->json($blocked)['error']['message']);
        $this->assertNotNull($this->em->find(SupplyGroup::class, $usedId));

        $deleted = $this->call(DeleteGroup::class, 'DELETE', '/admin/api/supply-groups/' . $emptyId, null, ['id' => (string) $emptyId]);
        $this->assertSame(204, $deleted->getStatusCode());
        $this->assertNull($this->em->find(SupplyGroup::class, $emptyId));

        $gone = $this->call(DeleteGroup::class, 'DELETE', '/admin/api/supply-groups/' . $emptyId, null, ['id' => (string) $emptyId]);
        $this->assertSame(404, $gone->getStatusCode());
    }

    public function test_order(): void
    {
        $a = $this->create($this->unique('A'));
        $b = $this->create($this->unique('B'));
        $c = $this->create($this->unique('C'));
        $totalBefore = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM supply_groups');

        $response = $this->call(SortGroups::class, 'PUT', '/admin/api/supply-groups/order', ['ids' => [$c['id'], 999999999, $b['id'], $a['id']]]);
        $this->assertSame(204, $response->getStatusCode());

        $this->em->clear();
        $positions = [];
        foreach ([$c, $b, $a] as $group) {
            $positions[] = $this->em->find(SupplyGroup::class, $group['id'])->getPosition();
        }
        $this->assertSame([1, 2, 3], $positions);
        // Groups the payload omitted are kept (appended after), not dropped, and nothing is created for unknown ids.
        $this->assertSame($totalBefore, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM supply_groups'));
        $rest = $this->em->getConnection()->fetchFirstColumn(
            'SELECT position FROM supply_groups WHERE id NOT IN (?, ?, ?) ORDER BY position, id',
            [$a['id'], $b['id'], $c['id']]
        );
        $this->assertSame(range(4, $totalBefore), array_map('intval', $rest));
    }

    public function test_order_rejects_a_bad_payload(): void
    {
        foreach ([[], ['ids' => 'x'], ['ids' => [1, 'a']]] as $body) {
            $response = $this->call(SortGroups::class, 'PUT', '/admin/api/supply-groups/order', $body);
            $this->assertSame(400, $response->getStatusCode(), json_encode($body));
        }
    }
}
