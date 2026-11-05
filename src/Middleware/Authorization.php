<?php

declare(strict_types=1);

namespace Middleware;

use Application\Services\PermissionRule;
use Domain\Repositories\UserPermissionsRepository;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response;
use Application\Http\JsonResponse;
use Psr\Http\Server\MiddlewareInterface;

final class Authorization implements MiddlewareInterface
{
    private PermissionRule $rule;

    public function __construct(UserPermissionsRepository $userPermissionsRepository)
    {
        // The allow/deny rule itself is PermissionRule's; this class only turns a refusal into a response.
        $this->rule = new PermissionRule($userPermissionsRepository);
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $user = $_SESSION['user'] ?? null;

        if ($user == null) {
            return Authentication::deny($request);
        }

        if ($this->rule->userMayOpen($user, $request->getUri()->getPath())) {
            return $handler->handle($request);
        }

        if (JsonResponse::isApiRequest($request)) {
            return JsonResponse::error(new Response(), 403, 'forbidden', 'Δεν έχετε δικαίωμα για αυτή την ενέργεια');
        }

        return (new Response())->withHeader('Location', '/login')->withStatus(302);
    }
}
