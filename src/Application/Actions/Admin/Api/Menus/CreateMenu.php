<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Menu;
use Domain\Enums\MenuType;
use Domain\Repositories\MenusRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateMenu
{
    public function __construct(private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $errors = [];
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Δώστε ένα όνομα (έως 64 χαρακτήρες)';
        }
        $type = MenuType::tryFrom((string) ($body['menuType'] ?? ''));
        if ($type === null) {
            $errors['menuType'] = 'Μη έγκυρος τύπος μενού';
        }
        $note = null;
        if (array_key_exists('note', $body) && $body['note'] !== null) {
            if (!is_scalar($body['note']) || mb_strlen(trim((string) $body['note'])) > 255) {
                $errors['note'] = 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες';
            } else {
                $note = trim((string) $body['note']) === '' ? null : trim((string) $body['note']);
            }
        }
        $source = null;
        if (isset($body['copyFromMenuId']) && $body['copyFromMenuId'] !== '') {
            $source = is_numeric($body['copyFromMenuId']) ? $this->menus->find((int) $body['copyFromMenuId']) : null;
            if ($source === null) {
                $errors['copyFromMenuId'] = 'Το μενού προς αντιγραφή δεν βρέθηκε';
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if ($this->menus->findOneBy(['name' => $name]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }

        $menu = new Menu();
        $menu->setName($name);
        $menu->setNote($note);
        $menu->setMenuType($type);
        $menu->setIsActive(true);
        $menu->setCreatedAt(new DateTimeImmutable());
        $this->support->em()->persist($menu);
        if ($source !== null) {
            $this->copy->copyMenu($source, $menu);
        }
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', 'Υπάρχει ήδη μενού με αυτό το όνομα', ['name' => 'Υπάρχει ήδη μενού με αυτό το όνομα']);
        }
        return JsonResponse::ok($response, ['menu' => MenuSerializer::detail($menu, $this->support->languages())], 201);
    }
}
