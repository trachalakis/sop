<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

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
     * The email check runs only when the address differs from the person's current one (compared trimmed and
     * case-insensitively): there is no unique index and existing rows already share addresses, so a blanket
     * check would refuse every edit to them.
     *
     * @param User|null $current the person being edited; null on create
     * @return array{rolesById: array<int, Role>, errors: array<string,string>}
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
            $changed = $current === null || mb_strtolower(trim($current->getEmailAddress())) !== $email;
            if ($changed && $support->emailInUse($email)) {
                $errors['email'] = self::EMAIL_TAKEN;
            }
        }
        return ['rolesById' => $rolesById, 'errors' => $errors];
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
        $deactivates = ($data['isActive'] ?? true) === false;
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

        if (($deactivates || $dropsWebmaster) && $support->webmasterIds(true) === [$user->getId()]) {
            return $deactivates
                ? 'Είναι ο τελευταίος ενεργός webmaster — δεν μπορεί να απενεργοποιηθεί'
                : 'Είναι ο τελευταίος ενεργός webmaster — δεν μπορείτε να του αφαιρέσετε τον ρόλο webmaster';
        }
        return null;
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
