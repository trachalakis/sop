<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\PrinterEndpointAccess;
use Application\Services\PrinterEndpointKey;
use Application\Actions\PrinterStatus;
use Application\Actions\Sdp;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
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

    public function test_an_unset_or_empty_key_is_unguarded_whatever_k_says(): void
    {
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('')));
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('?k=anything')));

        $_ENV['PRINTER_ENDPOINT_KEY'] = '';
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('')));
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('?k=anything')));
    }

    public function test_a_set_key_requires_a_matching_k(): void
    {
        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';

        $this->assertSame(PrinterEndpointAccess::Keyed, PrinterEndpointKey::check($this->request('?k=s3cret')), 'the right key');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=wrong')), 'a wrong key');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=s3cret2')), 'the key with something appended');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=s3cre')), 'the key truncated');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=s3creT')), 'same length, different case');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=%20s3cret')), 'the key with a leading space');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=s3cret%20')), 'the key with a trailing space');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('')), 'no k at all');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=')), 'an empty k');
    }

    public function test_a_numeric_looking_key_is_compared_as_a_string(): void
    {
        // Under loose equality '1e3' == '1000'; the comparison must be on the strings themselves.
        $_ENV['PRINTER_ENDPOINT_KEY'] = '1e3';

        $this->assertSame(PrinterEndpointAccess::Keyed, PrinterEndpointKey::check($this->request('?k=1e3')));
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=1000')));
    }

    public function test_an_array_valued_k_is_refused_not_fatal(): void
    {
        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';

        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k[]=s3cret')));
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k[]=x')));
    }

    public function test_check_tells_an_unguarded_endpoint_from_a_keyed_one_from_a_refusal(): void
    {
        // "Not configured" is unset, empty, or not a string. .env.example ships the empty
        // string, so an array_key_exists test would call every deployed install configured and the warning would never
        // fire.
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('')), 'unset');

        $_ENV['PRINTER_ENDPOINT_KEY'] = '';
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('?k=x')), 'empty');

        $_ENV['PRINTER_ENDPOINT_KEY'] = ['not', 'a', 'string'];
        $this->assertSame(PrinterEndpointAccess::Unguarded, PrinterEndpointKey::check($this->request('')), 'non-string');

        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';
        $this->assertSame(PrinterEndpointAccess::Keyed, PrinterEndpointKey::check($this->request('?k=s3cret')), 'right');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k=nope')), 'wrong');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('')), 'absent');
        $this->assertSame(PrinterEndpointAccess::Refused, PrinterEndpointKey::check($this->request('?k[]=s3cret')), 'array');
    }

    /**
     * `isConfigured()` is the same three-way test `check()` makes, published for the Printers page: a key set on
     * the server but missing from one device's two URLs makes that printer read dead for ever, and the page can
     * only say so if it can ask without a request in hand. A second copy of the test would be the one thing that
     * could drift from the guard it describes, so the two answers are compared here, case by case.
     */
    public function test_is_configured_is_the_same_three_way_test_the_guard_makes(): void
    {
        unset($_ENV['PRINTER_ENDPOINT_KEY']);
        $this->assertFalse(PrinterEndpointKey::isConfigured(), 'unset');

        // .env.example ships PRINTER_ENDPOINT_KEY="", so present-but-empty is not configured.
        $_ENV['PRINTER_ENDPOINT_KEY'] = '';
        $this->assertFalse(PrinterEndpointKey::isConfigured(), 'empty');

        $_ENV['PRINTER_ENDPOINT_KEY'] = ['not', 'a', 'string'];
        $this->assertFalse(PrinterEndpointKey::isConfigured(), 'non-string');

        $_ENV['PRINTER_ENDPOINT_KEY'] = '0';
        $this->assertTrue(PrinterEndpointKey::isConfigured(), "the string '0' is a key, falsy though it is");

        $_ENV['PRINTER_ENDPOINT_KEY'] = 's3cret';
        $this->assertTrue(PrinterEndpointKey::isConfigured(), 'set');

        // Whatever the guard calls unguarded, this calls unconfigured, and the other way about.
        foreach ([null, '', ['x'], '0', 's3cret'] as $value) {
            if ($value === null) {
                unset($_ENV['PRINTER_ENDPOINT_KEY']);
            } else {
                $_ENV['PRINTER_ENDPOINT_KEY'] = $value;
            }
            $this->assertSame(
                PrinterEndpointKey::check($this->request('')) === PrinterEndpointAccess::Unguarded,
                !PrinterEndpointKey::isConfigured(),
                'the guard and the question agree about ' . var_export($value, true)
            );
        }
    }

    /**
     * Both actions report "unauthenticated" once per process behind a static flag, so the warning does not put a
     * blocking file lock on the happy path of every poll. Every test that exercises that path resets the flag in its
     * own `setUp`, which means the **shipped** initial value is the one thing those tests cannot see: flip it to true
     * and they all stay green while production never logs the single line saying the guard is inert -- and that line
     * is the only mechanism spec 1.6 has for making the inert state visible. This reads the declared default, so it is
     * unaffected by whatever any other test has already done to the flag.
     */
    public function test_both_printer_endpoints_ship_ready_to_report_being_unauthenticated(): void
    {
        foreach ([Sdp::class, PrinterStatus::class] as $action) {
            $property = new ReflectionProperty($action, 'unauthenticatedReported');

            $this->assertFalse($property->getDefaultValue(), $action . ' must start out not having reported');
        }
    }
}
