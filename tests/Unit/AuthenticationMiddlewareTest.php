<?php

declare(strict_types=1);

namespace Tests\Unit;

use Middleware\Authentication;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\RecordingHandler;

final class AuthenticationMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function test_anonymous_page_request_redirects_without_running_handler(): void
    {
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function test_anonymous_api_request_gets_401_json(): void
    {
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('unauthenticated', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_logged_in_request_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);

        $this->assertTrue($handler->called);
        $this->assertSame('handled', (string) $response->getBody());
    }

    public function test_api_write_without_xhr_header_is_403_and_handler_not_run(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/tables/1'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_api_write_with_xhr_header_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/tables/1')->withHeader('X-Requested-With', 'XMLHttpRequest');
        (new Authentication())->process($request, $handler);

        $this->assertTrue($handler->called);
    }

    public function test_api_get_without_header_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/admin/api/tables'), $handler);

        $this->assertTrue($handler->called);
    }

    public function test_page_post_without_header_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', '/admin/tables'), $handler);

        $this->assertTrue($handler->called);
    }

    // ---- the users app's JSON API (spec 2026-11-03 ruling 6): the same two guarantees as /admin/api, from the same code

    public function test_users_app_api_write_without_xhr_header_is_403_and_handler_not_run(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_users_app_api_write_with_xhr_header_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/users-app/api/hours/toggle')->withHeader('X-Requested-With', 'XMLHttpRequest');
        (new Authentication())->process($request, $handler);

        $this->assertTrue($handler->called);
    }

    public function test_users_app_api_get_without_header_runs_handler(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/hours'), $handler);

        $this->assertTrue($handler->called);
    }

    public function test_anonymous_users_app_api_request_gets_401_json_not_a_redirect(): void
    {
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/users-app/api/hours'), $handler);

        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Location'));
        $this->assertSame('unauthenticated', json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_users_app_pages_keep_their_redirect_and_their_header_free_posts(): void
    {
        $anonymous = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/users-app/'), new RecordingHandler());
        $this->assertSame(302, $anonymous->getStatusCode());
        $this->assertSame('/login', $anonymous->getHeaderLine('Location'));

        // The legacy PIN form posts without the header: only the API namespace demands it.
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', '/users-app/update-pin'), $handler);
        $this->assertTrue($handler->called);

        // A path that merely starts with the same letters is not the API.
        $handler = new RecordingHandler();
        (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', '/users-app/apiary'), $handler);
        $this->assertTrue($handler->called);
    }

    public function test_shopping_lists_api_write_demands_the_xhr_header_and_anonymous_gets_401_json(): void
    {
        $_SESSION['user'] = new \stdClass();
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', '/shopping-lists-app/api/list'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(403, $response->getStatusCode());

        $handler = new RecordingHandler();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/shopping-lists-app/api/list')->withHeader('X-Requested-With', 'XMLHttpRequest');
        (new Authentication())->process($request, $handler);
        $this->assertTrue($handler->called);

        unset($_SESSION['user']);
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/shopping-lists-app/api/data'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Location'));
    }

    public function test_reservations_api_anonymous_read_gets_401_json_not_a_redirect(): void
    {
        unset($_SESSION['user']);
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/reservations-app/api/data'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Location'));
    }

    public function test_take_out_api_anonymous_read_gets_401_json_not_a_redirect(): void
    {
        unset($_SESSION['user']);
        $handler = new RecordingHandler();
        $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', '/take-out/api/data'), $handler);
        $this->assertFalse($handler->called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getHeaderLine('Location'));
    }

    public function test_percent_encoded_api_paths_are_api_paths_too(): void
    {
        // Slim routes on the decoded path; the guards must agree or an encoded spelling skips them.
        foreach (['/users-app/%61pi/hours/toggle', '/admin/%61pi/tables/1', '/users-app/api%2Fhours/toggle'] as $path) {
            $_SESSION['user'] = new \stdClass();
            $handler = new RecordingHandler();
            $response = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('POST', $path), $handler);
            $this->assertFalse($handler->called, $path);
            $this->assertSame(403, $response->getStatusCode(), $path);

            $_SESSION = [];
            $anonymous = (new Authentication())->process((new ServerRequestFactory())->createServerRequest('GET', $path), new RecordingHandler());
            $this->assertSame(401, $anonymous->getStatusCode(), $path);
        }
    }
}
