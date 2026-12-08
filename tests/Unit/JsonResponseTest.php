<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Http\JsonResponse;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class JsonResponseTest extends TestCase
{
    public function test_ok_writes_json_with_unescaped_unicode(): void
    {
        $response = JsonResponse::ok(new Response(), ['table' => ['name' => 'Τραπέζι 1']], 201);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('{"table":{"name":"Τραπέζι 1"}}', (string) $response->getBody());
    }

    public function test_ok_with_204_has_empty_body(): void
    {
        $response = JsonResponse::ok(new Response(), null, 204);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function test_error_shape_with_and_without_fields(): void
    {
        $plain = JsonResponse::error(new Response(), 404, 'not_found', 'Δεν βρέθηκε');
        $this->assertSame(404, $plain->getStatusCode());
        $this->assertSame(['error' => ['code' => 'not_found', 'message' => 'Δεν βρέθηκε']], json_decode((string) $plain->getBody(), true));

        $fields = JsonResponse::error(new Response(), 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => 'Υποχρεωτικό']);
        $this->assertSame(
            ['error' => ['code' => 'validation', 'message' => 'Μη έγκυρα στοιχεία', 'fields' => ['name' => 'Υποχρεωτικό']]],
            json_decode((string) $fields->getBody(), true)
        );
    }

    public function test_is_api_request_matches_prefix_only(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/admin/api/tables')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/admin/tables')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/api/graph-ql')));
    }

    public function test_is_api_request_reads_the_decoded_path_like_the_router(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/users-app/%61pi/hours/toggle')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/admin/%61pi/tables')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/users-app/api%2Fhours')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/%61piary')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/%2561pi/hours')), 'decoded once, as the router does');
    }

    public function test_is_api_request_covers_the_users_app_api_and_only_it(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/api/hours')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/users-app/api/hours/toggle')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/hours')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/api')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/users-app/apiary')));
    }

    public function test_is_api_request_covers_the_orders_app_api_and_only_it(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/orders-app/api/data')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/orders-app/api/orders')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/orders-app/')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/orders-app/api')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/orders-app/apiary')));
    }

    public function test_is_api_request_covers_the_shopping_lists_api_and_only_it(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/shopping-lists-app/api/data')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/shopping-lists-app/api/list')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/shopping-lists-app')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/shopping-lists-app/save')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/shopping-lists-app/apiary')));
    }

    public function test_is_api_request_covers_the_reservations_api_and_only_it(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/reservations-app/api/data')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/reservations-app/api/reservation')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/reservations-app/data')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/reservations-app/apiary')));
    }

    public function test_is_api_request_covers_the_take_out_api_and_only_it(): void
    {
        $factory = new ServerRequestFactory();
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/take-out/api/data')));
        $this->assertTrue(JsonResponse::isApiRequest($factory->createServerRequest('POST', '/take-out/api/orders/1/paid')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/take-out/')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/take-out/requests/pending')));
        $this->assertFalse(JsonResponse::isApiRequest($factory->createServerRequest('GET', '/take-out/apiary')));
    }
}
