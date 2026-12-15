<?php

declare(strict_types=1);

namespace Application\Actions;

use Application\Settings\Settings;
use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class Login
{
	public function __construct(
        private Twig $twig,
        private UsersRepository $usersRepository,
        private Settings $settings
    ) { }

	public function __invoke(Request $request, Response $response)
	{
		$loginError = false;
		$email = '';

		if ($request->getMethod() == 'POST') {
        	$requestParams = $request->getParsedBody();
        	$email = (string) ($requestParams['emailAddress'] ?? '');

        	$user = $this->usersRepository->findOneBy([
                'emailAddress' => $email,
                'isActive' => true
            ]);

            if ($user != null) {
                if (password_verify((string) ($requestParams['password'] ?? ''), $user->getPasswordHash())) {
                	$_SESSION['user'] = $user;

                    $roleNames = array_map(fn($r) => $r->getName(), $user->getRoles());
                    if (array_intersect(\Domain\Entities\Role::ALL_ACCESS, $roleNames) !== []) {
                        return $response->withHeader('Location', '/admin/')->withStatus(302);
                    }
                    if (in_array('terminal', $roleNames)) {
                        return $response->withHeader('Location', '/take-out/')->withStatus(302);
                    }
                    if (in_array('employee', $roleNames)) {
                        return $response->withHeader('Location', '/users-app/')->withStatus(302);
                    }
                    if (in_array('waiter', $roleNames)) {
                        return $response->withHeader('Location', '/orders-app/')->withStatus(302);
                    }
                }
            }

            // Reached only when the POST did not authenticate into a known role.
            $loginError = true;
        }

		return $this->twig->render($response, 'login.twig', [
            'loginError' => $loginError,
            'email' => $email,
            // The Globals middleware (which sets siteName) does not run on the unauthenticated /login route.
            'siteName' => $this->settings->get('siteName'),
        ]);
	}
}
