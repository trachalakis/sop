<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Http\RouteId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouteIdTest extends TestCase
{
    public static function usableIds(): array
    {
        return [
            'one' => ['1', 1],
            'many digits' => ['999999', 999999],
            'the largest int4' => ['2147483647', RouteId::MAX],
            'already an int' => [7, 7],
            'leading zeros' => ['0000000000000000042', 42],
        ];
    }

    #[DataProvider('usableIds')]
    public function test_a_usable_id_comes_back_as_an_int(mixed $given, int $expected): void
    {
        $this->assertSame($expected, RouteId::from($given));
        $this->assertSame($expected, RouteId::of(['id' => $given]));
    }

    public static function unusableIds(): array
    {
        return [
            'absent' => [null],
            'empty' => [''],
            'zero' => ['0'],
            'letters' => ['abc'],
            'mixed' => ['12a'],
            'negative' => ['-1'],
            'negative int' => [-1],
            'zero int' => [0],
            'decimal' => ['1.5'],
            'spaced' => [' 1'],
            'past int4' => ['2147483648'],
            'well past int4' => ['3000000000'],
            'past php int' => ['99999999999999999999999'],
            'past int4 as int' => [2147483648],
            'an array' => [['1']],
            'a bool' => [true],
        ];
    }

    #[DataProvider('unusableIds')]
    public function test_an_unusable_id_is_null_for_from_and_zero_for_of(mixed $given): void
    {
        $this->assertNull(RouteId::from($given));
        // 0 is the no-such-record value the API actions already hand to find(), so each keeps its own 404.
        $this->assertSame(0, RouteId::of(['id' => $given]));
    }

    public function test_of_reads_the_named_key_and_tolerates_a_missing_one(): void
    {
        $this->assertSame(5, RouteId::of(['itemId' => '5'], 'itemId'));
        $this->assertSame(0, RouteId::of([], 'itemId'));
        $this->assertSame(0, RouteId::of([]));
    }
}
