<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Roles;

use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Domain\Entities\Role;

/** The checks that need the database or the role's identity, shared by the role actions. */
final class RoleGuards
{
    public const NAME_TAKEN = 'Υπάρχει ήδη ρόλος με αυτό το όνομα';
    public const NOT_FOUND = 'Ο ρόλος δεν βρέθηκε';

    /**
     * The refusal when a reserved role is asked to take another name, or null.
     *
     * Runs on the raw body, before the name is validated: a reserved role refuses every other name, however
     * well formed, so a field error for it would only send the owner on to a second refusal. Resending the
     * role's own name is a no-op.
     */
    public static function refuseReservedRename(Role $role, array $body): ?string
    {
        if ($role->isReserved() && array_key_exists('name', $body) && $body['name'] !== $role->getName()) {
            return 'Ο ρόλος «' . $role->getName() . '» χρησιμοποιείται από την ίδια την εφαρμογή — δεν μπορεί να μετονομαστεί';
        }
        return null;
    }

    /**
     * The field error when this name belongs to another role, as an `errors` array to merge, or [].
     *
     * A form-field typo, so a 422 on `name`, not a 409. Resending the role's own name is not a duplicate.
     * `roles.name` is unique, so the flush is the backstop for two requests racing past this check.
     *
     * @param Role|null $current the role being edited; null on create
     * @return array<string,string>
     */
    public static function nameErrors(array $data, ?Role $current, StaffApiSupport $support): array
    {
        if (!array_key_exists('name', $data)) {
            return [];
        }
        $holder = $support->roles()->findOneBy(['name' => $data['name']]);
        return $holder !== null && $holder !== $current ? ['name' => self::NAME_TAKEN] : [];
    }

    /**
     * The refusal when this save would orphan a permission row, or null.
     *
     * `user_permissions.allowed_roles` holds role NAMES, so renaming a role that a permission lists would
     * silently take that access away from everyone holding the role. (The reserved roles are already refused
     * by refuseReservedRename().)
     */
    public static function refuseOnSave(Role $role, array $data, StaffApiSupport $support): ?string
    {
        if (!array_key_exists('name', $data) || $data['name'] === $role->getName()) {
            return null;
        }
        $permissions = $support->permissionsNaming($role->getName());
        return $permissions === 0
            ? null
            : 'Ο ρόλος «' . $role->getName() . '» αναφέρεται σε ' . self::permissions($permissions)
                . ' — δεν μπορεί να μετονομαστεί, γιατί θα έχαναν την πρόσβαση όσοι τον έχουν';
    }

    /**
     * The Greek refusal when this role cannot be deleted, or null when nothing stands in the way.
     *
     * A reserved role first, then everything that still uses the role. The count is a check beforehand because
     * `user_roles` and `daily_role_slots` both cascade: a delete would strip the role from people and wipe it
     * from the schedule without a word. People count whether active or not: a former employee's record keeps
     * the role, and the owner can take it off them on the Staff page.
     *
     * @param array{people: int, slots: int, permissions: int} $blockers from `StaffApiSupport::roleBlockers()`
     */
    public static function refuseOnDelete(Role $role, array $blockers): ?string
    {
        if ($role->isReserved()) {
            return 'Ο ρόλος «' . $role->getName() . '» χρησιμοποιείται από την ίδια την εφαρμογή — δεν μπορεί να διαγραφεί';
        }
        $clauses = [];
        if ($blockers['people'] > 0) {
            $clauses[] = $blockers['people'] === 1
                ? 'τον έχει 1 άτομο, ενεργό ή ανενεργό'
                : 'τον έχουν ' . $blockers['people'] . ' άτομα, ενεργά ή ανενεργά';
        }
        if ($blockers['slots'] > 0) {
            $clauses[] = 'είναι ορισμένος σε ' . ($blockers['slots'] === 1
                ? '1 ημερήσια θέση'
                : $blockers['slots'] . ' ημερήσιες θέσεις') . ' του προγράμματος εργασίας';
        }
        if ($blockers['permissions'] > 0) {
            $clauses[] = 'αναφέρεται σε ' . self::permissions($blockers['permissions']);
        }
        if ($clauses === []) {
            return null;
        }
        $last = array_pop($clauses);
        $list = $clauses === [] ? $last : implode(', ', $clauses) . ' και ' . $last;
        return 'Ο ρόλος «' . $role->getName() . '» δεν μπορεί να διαγραφεί — ' . $list;
    }

    private static function permissions(int $count): string
    {
        return $count === 1 ? '1 δικαίωμα πρόσβασης' : $count . ' δικαιώματα πρόσβασης';
    }
}
