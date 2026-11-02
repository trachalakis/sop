<?php

declare(strict_types=1);

namespace Application\Actions\UsersApp;

use Domain\Repositories\UsersRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class UpdatePin
{
    public function __construct(
        private UsersRepository $usersRepository,
        private Twig $twig
    ) {
    }

    public function __invoke(Request $request, Response $response)
    {
        $user = $this->usersRepository->find(($_SESSION['user'])->getId());

        

        if ($request->getMethod() == 'POST') {
            $requestParams = $request->getParsedBody();

            if ($user != null) {
                // The PIN column, not the password: the two split on 2026-11-04 (/login checks the password only).
                if ($user->getPinHash() !== null && password_verify($requestParams['oldPin'], $user->getPinHash())) {
                    $user->setPin($requestParams['newPin']);

                    $this->usersRepository->persist($user);


                    //$response->getBody()->write('Επι');
                    //return $response;
                    return $response->withHeader('Location', '/users-app/')->withStatus(302);
                }
            }
        }

        return $this->twig->render($response, 'users_app/update_pin.twig', ['user' => $user]);
    }
}