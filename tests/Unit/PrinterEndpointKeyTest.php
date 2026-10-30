<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\PrinterEndpointKey;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Pure unit: no database. The guard reads PRINTER_ENDPOINT_KEY from $_ENV, so each test sets it and tearDown puts back
 * whatever was there, whether that was a value or nothing at all.
 */
final class PrinterEndpointKeyTest extends TestCase
{
    private bool $hadKey;
    private mixed $originalKey;

    protected function setUp(): void
    {
        $this->hadKey = array_key_exists('PRINTER_ENDPOINT_KEY', $_ENV);
        $this->originalKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadKey) {
            $_ENV['PRINTER_ENDPOINT_KEY'] = $this->originalKey;
        } else {
            unset($_ENV['PRINTER_ENDPOINT_KEY']);
        }
    }

    private function request(string $query): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/printers/status' . $query)
            ->withQueryParams($this->parse($query));
    }

    /** @return array<string, mixed> */
    private function parse(string $query): array
    {
        parse_str(ltrim($query, '?'), $params);
        return $params;
    }

    public function test_an_unset_key_allows_everything(): void
    {
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('')));
        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('?k=anything')));

        $_ENV['PRINTER_ENDPOINT_KEY'] = '';
        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('')));
        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('?k=anything')));
    }

    public function test_a_set_key_requires_a_matching_k(): void
    {
        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';

        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('?k=s3cret')), 'the right key');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=wrong')), 'a wrong key');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=s3cret2')), 'the key with something appended');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=s3cre')), 'the key truncated');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=s3creT')), 'same length, different case');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=%20s3cret')), 'the key with a leading space');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=s3cret%20')), 'the key with a trailing space');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('')), 'no k at all');
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=')), 'an empty k');
    }

    public function test_a_numeric_looking_key_is_compared_as_a_string(): void
    {
        // Under loose equality '1e3' == '1000'; the comparison must be on the strings themselves.
        $_ENV['PRINTER_ENDPOINT_KEY'] = '1e3';

        $this->assertTrue(PrinterEndpointKey::isAllowed($this->request('?k=1e3')));
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k=1000')));
    }

    public function test_an_array_valued_k_is_refused_not_fatal(): void
    {
        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';

        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k[]=s3cret')));
        $this->assertFalse(PrinterEndpointKey::isAllowed($this->request('?k[]=x')));
    }
}
