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
}
