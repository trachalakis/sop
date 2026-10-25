<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Actions\Admin\Api\Staff\Input\PersonInput;
use Domain\Entities\Role;
use Domain\Entities\User;

/** The checks that need the database, shared by the create and update actions. */
final class StaffGuards
{
    public const EMAIL_TAKEN = 'Υπάρχει ήδη άτομο με αυτό το email';
    public const ROLE_UNKNOWN = 'Κάποιος από τους ρόλους δεν υπάρχει';

    /**
     * Looks up the submitted roles and checks the email is free, so a form shows every field error at once.
     *
     * The email format and uniqueness checks run only when the address differs from the person's current one
     * (compared trimmed and case-insensitively): there is no unique index, existing rows share addresses, and some
     * hold '' or a bare word, so a blanket check would refuse every edit to them. A new person always gets both.
     * `parse()` records an error for a key only when it could not read it, so no key is checked twice here.
     *
     * An email found unchanged is also dropped from the returned `data`: it was accepted without validation, and
     * `Login` matches `email_address` exactly, so writing back a case- or whitespace-different copy would silently
     * rename the person's sign-in username. Callers must save from the returned `data`, not their own.
     *
     * @param User|null $current the person being edited; null on create
     * @return array{rolesById: array<int, Role>, errors: array<string,string>, data: array}
     */
    public static function lookupErrors(array $data, ?User $current, StaffApiSupport $support): array
    {
        $errors = [];
        $rolesById = [];
        if (array_key_exists('roleIds', $data)) {
            $rolesById = $support->rolesById($data['roleIds']);
            if ($rolesById === null) {
                $rolesById = [];
                $errors['roleIds'] = self::ROLE_UNKNOWN;
            }
        }
        if (array_key_exists('email', $data)) {
            $email = mb_strtolower($data['email']);
            // Resending the stored value is always accepted, whatever it holds (see the method comment).
            $changed = $current === null || mb_strtolower(trim($current->getEmailAddress())) !== $email;
            if ($changed) {
                if (PersonInput::emailError($data['email']) !== null) {
                    $errors['email'] = PersonInput::EMAIL_INVALID;
                } elseif ($support->emailInUse($email)) {
                    $errors['email'] = self::EMAIL_TAKEN;
                }
            } else {
                unset($data['email']);
            }
        }
        return ['rolesById' => $rolesById, 'errors' => $errors, 'data' => $data];
    }

    /**
     * The Greek refusal when this save would lock the owner out of the back office, or null when it is fine.
     *
     * Two rules: nobody may deactivate themselves or take `webmaster` off themselves, and the last ACTIVE
     * webmaster keeps the role and stays active (an inactive webmaster cannot sign in, so does not count).
     *
     * @param array $data parsed input; only `isActive` and `roleIds` matter here
     */
    public static function refuseOnSave(User $user, array $data, StaffApiSupport $support): ?string
    {
        // Both rules are about the transition, not the submitted value: resending the current state is a no-op.
        $deactivates = ($data['isActive'] ?? true) === false && $user->getIsActive();
        $dropsWebmaster = false;
        if (array_key_exists('roleIds', $data)) {
            $roles = $support->rolesById($data['roleIds']);
            // An unknown role is a validation error answered before this runs; nothing to refuse here.
            $dropsWebmaster = $roles !== null
                && self::hasWebmaster($user->getRoles())
                && !self::hasWebmaster($roles);
        }

        if ($user->getId() === $support->sessionUserId()) {
            if ($deactivates) {
                return 'Δεν μπορείτε να απενεργοποιήσετε τον δικό σας λογαριασμό';
            }
            if ($dropsWebmaster) {
                return 'Δεν μπορείτε να αφαιρέσετε από τον εαυτό σας τον ρόλο webmaster';
            }
        }

        if (($deactivates || $dropsWebmaster) && self::isOnlyActiveWebmaster($user, $support)) {
            return $deactivates
                ? 'Το άτομο είναι ο τελευταίος ενεργός webmaster — δεν μπορεί να απενεργοποιηθεί'
                : 'Το άτομο είναι ο τελευταίος ενεργός webmaster — δεν μπορεί να χάσει τον ρόλο webmaster';
        }
        return null;
    }

    /**
     * The Greek refusal when this person cannot be deleted, or null when nothing stands in the way.
     *
     * Three rules, in this order: nobody deletes themselves; the last ACTIVE webmaster stays (same count as
     * `refuseOnSave`, an inactive webmaster cannot sign in); and nobody with history is deleted. The history
     * rule is a count, not a catch: `work_shifts` cascades and `orders` has no foreign key at all, so only a
     * check beforehand stops a delete erasing shifts or orphaning orders.
     *
     * @param array{scans: int, shifts: int, orders: int, tokens: int} $blockers from `StaffApiSupport::blockers()`
     */
    public static function refuseOnDelete(User $user, array $blockers, StaffApiSupport $support): ?string
    {
        if ($user->getId() === $support->sessionUserId()) {
            return 'Δεν μπορείτε να διαγράψετε τον δικό σας λογαριασμό';
        }
        if (self::isOnlyActiveWebmaster($user, $support)) {
            return 'Το άτομο είναι ο τελευταίος ενεργός webmaster — δεν μπορεί να διαγραφεί';
        }
        return self::blockedBy($blockers);
    }

    /** The refusal naming what the person has, or null when they have nothing. Kinds with a zero count are left out. */
    public static function blockedBy(array $blockers): ?string
    {
        // [singular, plural] per kind. "Ωράρια" is what the back office calls the scans tab; "καταγεγραμμένα" keeps
        // it apart from the scheduled shifts («βάρδιες»). Tokens are one signed-in device each.
        $nouns = [
            'scans' => ['καταγεγραμμένο ωράριο', 'καταγεγραμμένα ωράρια'],
            'shifts' => ['βάρδια', 'βάρδιες'],
            'orders' => ['παραγγελία', 'παραγγελίες'],
            'tokens' => ['συνδεδεμένη συσκευή', 'συνδεδεμένες συσκευές'],
        ];
        $clauses = [];
        foreach ($nouns as $kind => [$one, $many]) {
            $count = $blockers[$kind] ?? 0;
            if ($count > 0) {
                $clauses[] = $count . ' ' . ($count === 1 ? $one : $many);
            }
        }
        if ($clauses === []) {
            return null;
        }
        $last = array_pop($clauses);
        $list = $clauses === [] ? $last : implode(', ', $clauses) . ' και ' . $last;
        return 'Έχει ' . $list . ' — απενεργοποιήστε τον/την αντί να διαγραφεί';
    }

    private static function isOnlyActiveWebmaster(User $user, StaffApiSupport $support): bool
    {
        $ids = $support->webmasterIds(true);
        return count($ids) === 1 && $ids[0] === $user->getId();
    }

    /** @param iterable<Role> $roles */
    private static function hasWebmaster(iterable $roles): bool
    {
        foreach ($roles as $role) {
            if ($role->getName() === 'webmaster') {
                return true;
            }
        }
        return false;
    }
}
