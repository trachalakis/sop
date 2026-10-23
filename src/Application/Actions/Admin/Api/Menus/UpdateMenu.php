<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Enums\MenuType;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateMenu
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $errors = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '' || mb_strlen($name) > 64) {
                $errors['name'] = 'Δώστε ένα όνομα (έως 64 χαρακτήρες)';
            } else {
                $other = $this->menus->findOneBy(['name' => $name]);
                if ($other !== null && $other->getId() !== $menu->getId()) {
                    return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
                }
                $menu->setName($name);
            }
        }
        if (array_key_exists('menuType', $body)) {
            $type = MenuType::tryFrom((string) $body['menuType']);
            if ($type === null) {
                $errors['menuType'] = 'Μη έγκυρος τύπος μενού';
            } else {
                $menu->setMenuType($type);
            }
        }
        if (array_key_exists('note', $body)) {
            if ($body['note'] !== null && (!is_scalar($body['note']) || mb_strlen(trim((string) $body['note'])) > 255)) {
                $errors['note'] = 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες';
            } else {
                $trimmed = $body['note'] === null ? '' : trim((string) $body['note']);
                $menu->setNote($trimmed === '' ? null : $trimmed);
            }
        }
        if (array_key_exists('isActive', $body)) {
            $menu->setIsActive(filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN));
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }
        return JsonResponse::ok($response, ['menu' => MenuSerializer::summary($menu, $this->menus->countsByMenu()[$menu->getId()] ?? null)]);
    }
}
