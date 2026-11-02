<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\UsersApp\UpdatePin;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\ApiTestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The users-app change-PIN screen after the 2026-11-04 split: the old PIN is checked against `pin_hash` and the
 * new one written there — `/login`'s `password_hash` never moves from here.
 */
final class UpdatePinFlowTest extends ApiTestCase
{
    private function post(array $body): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/users-app/update-pin')->withParsedBody($body);
        $action = $this->container->get(UpdatePin::class);
        return $action($request, new Response());
    }

    public function test_the_change_pin_screen_moves_only_the_pin_hash(): void
    {
        $user = StaffEntitiesTest::makeUser($this->em, 'Pin Flow', 'pinflow-' . bin2hex(random_bytes(4)) . '@example.test');
        $user->setPin('2580');
        $this->em->flush();
        $_SESSION['user'] = $user;
        $passwordHash = $user->getPasswordHash();

        $response = $this->post(['oldPin' => '2580', 'newPin' => '1470']);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertTrue(password_verify('1470', $user->getPinHash()));
        $this->assertSame($passwordHash, $user->getPasswordHash(), 'the login password never moves from the PIN screen');
    }

    public function test_a_wrong_old_pin_changes_nothing_even_when_it_matches_the_password(): void
    {
        // The pre-split trap: makeUser's ctor secret ('1234') seeds password_hash only. A PIN set later diverges, and
        // the OLD password must no longer pass the PIN check — the populations deliberately differ here.
        $user = StaffEntitiesTest::makeUser($this->em, 'Pin Flow Wrong', 'pinflow-' . bin2hex(random_bytes(4)) . '@example.test');
        $user->setPin('9999');
        $this->em->flush();
        $_SESSION['user'] = $user;
        $pinHash = $user->getPinHash();

        $response = $this->post(['oldPin' => '1234', 'newPin' => '1470']);

        $this->assertSame(200, $response->getStatusCode(), 'no redirect: the form re-renders');
        $this->assertSame($pinHash, $user->getPinHash());
    }
}
