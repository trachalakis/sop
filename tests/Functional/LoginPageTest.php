<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Login;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The redesigned /login page: it renders the sign-in form, and on a failed POST it shows the error and keeps the
 * typed email (the old page re-rendered silently). The redirect-by-role behaviour is unchanged and covered by the
 * GraphQL login path elsewhere.
 */
final class LoginPageTest extends DatabaseTestCase
{
    private function render(string $method, array $body = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/login');
        if ($body !== []) {
            $request = $request->withParsedBody($body);
        }
        $response = $this->container->get(Login::class)($request, new Response());
        $this->assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    public function test_a_get_renders_the_sign_in_form_with_no_error(): void
    {
        $html = $this->render('GET');
        $this->assertStringContainsString('Συνδεθείτε στον λογαριασμό σας', $html);
        $this->assertStringContainsString('name="emailAddress"', $html);
        $this->assertStringContainsString('name="password"', $html);
        $this->assertStringNotContainsString('δεν αναγνωρίζονται', $html);
        $this->assertStringNotContainsString('class="signin is-error"', $html);
    }

    public function test_an_unknown_login_shows_the_error_and_keeps_the_email(): void
    {
        $email = 'nobody-' . bin2hex(random_bytes(3)) . '@example.test';
        $html = $this->render('POST', ['emailAddress' => $email, 'password' => 'whatever']);
        $this->assertStringContainsString('δεν αναγνωρίζονται', $html);
        $this->assertStringContainsString('class="signin is-error"', $html);
        $this->assertStringContainsString('value="' . $email . '"', $html);
    }
}
