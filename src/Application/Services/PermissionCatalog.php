<?php

declare(strict_types=1);

namespace Application\Services;

/**
 * Gives each user_permissions path a group, a label and a description for the Staff page.
 * Paths not listed here still render, under "Άλλα", labelled by the path itself.
 */
final class PermissionCatalog
{
    private const APPS = 'Εφαρμογές';
    private const ADMIN = 'Διαχείριση';
    private const OTHER = 'Άλλα';

    private const PATHS = [
        '/orders-app/*' => [self::APPS, 'Παραγγελίες', 'Τραπέζια, παραγγελίες, πληρωμές, λογαριασμοί'],
        '/reservations-app/*' => [self::APPS, 'Κρατήσεις', 'Κρατήσεις και κατανομή τραπεζιών'],
        '/users-app/*' => [self::APPS, 'Προσωπικό (αυτοεξυπηρέτηση)', 'Ωράριο, κάρτα, αυτοπαραδόσεις'],
        '/print-jobs/create' => [self::APPS, 'Εκτυπώσεις', 'Αποστολή εκτύπωσης σε εκτυπωτή'],
        'shopping-lists-app/save' => [self::APPS, 'Ψώνια — αποθήκευση λίστας', ''],
        'shopping-lists-app/update' => [self::APPS, 'Ψώνια — αλλαγή λίστας', ''],
        'admin/shopping-lists/save' => [self::ADMIN, 'Λίστες ψωνιών — αποθήκευση', ''],
        'admin/shopping-lists/update' => [self::ADMIN, 'Λίστες ψωνιών — αλλαγή', ''],
        '/admin/graph-ql' => [self::ADMIN, 'GraphQL API', 'Η εφαρμογή κινητού διαβάζει από εδώ'],
    ];

    /** @return array{group: string, label: string, description: string} */
    public static function describe(string $path): array
    {
        if (!isset(self::PATHS[$path])) {
            return ['group' => self::OTHER, 'label' => $path, 'description' => ''];
        }
        [$group, $label, $description] = self::PATHS[$path];
        return ['group' => $group, 'label' => $label, 'description' => $description];
    }

    /** @return array<int, string> in display order */
    public static function groups(): array
    {
        return [self::APPS, self::ADMIN, self::OTHER];
    }
}
