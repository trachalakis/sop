<?php

declare(strict_types=1);

namespace Tests\Unit;

use Domain\Services\PrinterName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule that stands between a stranger's string and either forging a printer's health (`/printers/status`) or
 * draining another printer's queue (`/printers/sdp`). It is one copy because it was two, byte-identical, and this
 * programme's own scar is a rule that existed in two copies with different guards — so it is tested here, directly,
 * as well as through each endpoint.
 */
final class PrinterNameTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function notNames(): iterable
    {
        yield 'null' => [null];
        yield 'an integer' => [5];
        yield 'an array, which is what ?ID[]=x makes' => [['Bar']];
        yield 'a boolean' => [true];
        yield 'an object' => [new \stdClass()];
        yield 'the empty string' => [''];
        yield 'a name with a NUL in it' => ["Bar\0junk"];
        yield 'a name that is only a NUL' => ["\0"];
        yield 'a name with a NUL at the front' => ["\0Bar"];
        yield 'a name in another encoding' => ["Bar\xff"];
        yield 'a lone UTF-16 surrogate' => ["\xed\xa0\x80"];
    }

    #[DataProvider('notNames')]
    public function test_what_cannot_be_a_printer_name(mixed $value): void
    {
        $this->assertFalse(PrinterName::isAddressable($value));
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'a plain name' => ['Bar'];
        yield 'a Greek name' => ['Ταμείο'];
        yield 'a name with a space' => ['Pass 2'];
        yield 'a name of one character' => ['x'];
        yield 'a name that is only a space, which is a bad name but a nameable one' => [' '];
        yield 'a name with an emoji' => ['Bar 🍺'];
        yield 'a long name' => [str_repeat('a', 1000)];
    }

    #[DataProvider('names')]
    public function test_what_can(string $value): void
    {
        $this->assertTrue(PrinterName::isAddressable($value));
    }

    /**
     * The NUL case is the reason this is a rule rather than a cast, so it gets its own named test: libpq reads a NUL
     * as the end of the string, so a bound parameter of "Bar\0junk" reaches Postgres as "Bar" and would match — and
     * drain the queue of — the printer called Bar. Both endpoints match on a name the device sent.
     */
    public function test_a_nul_byte_is_refused_because_postgres_would_truncate_at_it(): void
    {
        $this->assertTrue(PrinterName::isAddressable('Bar'));
        $this->assertFalse(PrinterName::isAddressable("Bar\0junk"));
    }
}
