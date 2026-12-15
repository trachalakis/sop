<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Permissions;

use Application\Actions\Admin\Api\Staff\StaffApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\PermissionRowSerializer;
use Domain\Entities\Role;
use Domain\Entities\UserPermission;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Sets which roles one permission path allows: one cell of the permission matrix.
 *
 * The body's `roleNames` is the whole new list, so a role missing from it is removed. An empty list is valid:
 * the row stays (that is what keeps the path visible on the page) and the Authorization middleware then admits
 * only `owner`, the same as for a path with no row at all.
 */
final class SetPermissionRoles
{
    public const NOT_FOUND = 'Το δικαίωμα πρόσβασης δεν βρέθηκε';
    public const OWNER = 'Ο ιδιοκτήτης έχει πρόσβαση πάντα';
    public const MANAGER = 'Ο διαχειριστής έχει πρόσβαση πάντα';
    public const NOT_A_LIST = 'Δώστε τη λίστα των ρόλων';
    public const NOT_TEXT = 'Κάθε ρόλος πρέπει να δίνεται με το όνομά του';

    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $permission = $this->support->permissions()->find(RouteId::of($args));
        if ($permission === null) {
            return JsonResponse::error($response, 404, 'not_found', self::NOT_FOUND);
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        // Validated here, before the setter: setAllowedRoles() filters blanks and '0' away, which would turn a
        // list of garbage into a valid empty one.
        $parsed = $this->roleNames($body, $permission);
        if (is_string($parsed)) {
            $message = in_array($parsed, [self::OWNER, self::MANAGER], true) ? $parsed : 'Μη έγκυρα στοιχεία';
            return JsonResponse::error($response, 422, 'validation', $message, ['roleNames' => $parsed]);
        }

        $permission->setAllowedRoles($parsed);
        $this->support->flush();
        return JsonResponse::ok($response, ['permission' => PermissionRowSerializer::toArray($permission)]);
    }

    /**
     * The submitted names, trimmed and de-duplicated in the order sent, or the field error as a string.
     *
     * A name must be an existing role, with one exception: a name this row already holds is kept when it is
     * sent again. The matrix has no column for a role that was deleted since, so the page can only send such
     * a name back, and refusing it would leave the row uneditable; dropping it is the caller's choice, by
     * leaving it out.
     *
     * @return string[]|string
     */
    private function roleNames(array $body, UserPermission $permission): array|string
    {
        $submitted = $body['roleNames'] ?? null;
        if (!is_array($submitted) || !array_is_list($submitted)) {
            return self::NOT_A_LIST;
        }
        $names = [];
        foreach ($submitted as $name) {
            if (!is_string($name)) {
                return self::NOT_TEXT;
            }
            $name = trim($name);
            if ($name === '') {
                return self::NOT_TEXT;
            }
            $names[] = $name;
        }
        $names = array_values(array_unique($names));

        // owner and manager bypass Authorization before any row is read, so listing either would be a lie.
        if (in_array(Role::OWNER, $names, true)) {
            return self::OWNER;
        }
        if (in_array(Role::MANAGER, $names, true)) {
            return self::MANAGER;
        }
        $held = $permission->getAllowedRoles();
        $candidates = array_values(array_diff($names, $held));
        $known = [];
        if ($candidates !== []) {
            foreach ($this->support->roles()->findBy(['name' => $candidates]) as $role) {
                $known[$role->getName()] = true;
            }
        }
        foreach ($candidates as $name) {
            if (!isset($known[$name])) {
                return 'Δεν υπάρχει ρόλος «' . $name . '»';
            }
        }
        return $names;
    }
}
