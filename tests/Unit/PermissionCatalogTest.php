<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\PermissionCatalog;
use PHPUnit\Framework\TestCase;

final class PermissionCatalogTest extends TestCase
{
    public function test_known_paths_are_described(): void
    {
        $expected = [
            '/orders-app/*' => ['Εφαρμογές', 'Παραγγελίες'],
            '/reservations-app/*' => ['Εφαρμογές', 'Κρατήσεις'],
            '/users-app/*' => ['Εφαρμογές', 'Προσωπικό (αυτοεξυπηρέτηση)'],
            '/print-jobs/create' => ['Εφαρμογές', 'Εκτυπώσεις'],
            'shopping-lists-app/save' => ['Εφαρμογές', 'Ψώνια — αποθήκευση λίστας'],
            'shopping-lists-app/update' => ['Εφαρμογές', 'Ψώνια — αλλαγή λίστας'],
            'admin/shopping-lists/save' => ['Διαχείριση', 'Λίστες ψωνιών — αποθήκευση'],
            'admin/shopping-lists/update' => ['Διαχείριση', 'Λίστες ψωνιών — αλλαγή'],
            '/admin/graph-ql' => ['Διαχείριση', 'GraphQL API'],
        ];

        foreach ($expected as $path => [$group, $label]) {
            $described = PermissionCatalog::describe($path);
            $this->assertSame($group, $described['group'], $path);
            $this->assertSame($label, $described['label'], $path);
            $this->assertArrayHasKey('description', $described, $path);
        }
    }

    public function test_descriptions_are_the_agreed_copy(): void
    {
        $expected = [
            '/orders-app/*' => 'Τραπέζια, παραγγελίες, πληρωμές, λογαριασμοί',
            '/reservations-app/*' => 'Κρατήσεις και κατανομή τραπεζιών',
            '/users-app/*' => 'Ωράριο, κάρτα, αυτοπαραδόσεις',
            '/print-jobs/create' => 'Αποστολή εκτύπωσης σε εκτυπωτή',
            '/admin/graph-ql' => 'Η εφαρμογή κινητού διαβάζει από εδώ',
            'shopping-lists-app/save' => '',
            'shopping-lists-app/update' => '',
            'admin/shopping-lists/save' => '',
            'admin/shopping-lists/update' => '',
        ];

        foreach ($expected as $path => $description) {
            $this->assertSame($description, PermissionCatalog::describe($path)['description'], $path);
        }
    }

    public function test_an_unknown_path_describes_itself(): void
    {
        $this->assertSame(
            ['group' => 'Άλλα', 'label' => '/admin/api/whatever', 'description' => ''],
            PermissionCatalog::describe('/admin/api/whatever')
        );
    }

    public function test_groups_come_in_display_order(): void
    {
        $this->assertSame(['Εφαρμογές', 'Διαχείριση', 'Άλλα'], PermissionCatalog::groups());
    }
}
