<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\Settings\SettingsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettingsSchemaTest extends TestCase
{
    private const GOOD = ['length' => 150, 'first' => '13:00', 'last' => '00:30', 'slot' => 30, 'ahead' => 90, 'hold' => 0];

    public function test_every_default_passes_its_own_rule(): void
    {
        foreach (SettingsSchema::sections() as $section) {
            $defaults = SettingsSchema::defaults($section);
            $this->assertSame([$defaults, []], SettingsSchema::validate($section, $defaults), $section);
            $this->assertSame($defaults, SettingsSchema::resolve($section, []), $section);
        }
    }

    public function test_reservations_defaults(): void
    {
        $this->assertSame(
            ['length' => 120, 'first' => '12:00', 'last' => '23:00', 'slot' => 15, 'ahead' => 60, 'hold' => 15],
            SettingsSchema::defaults('reservations')
        );
        $this->assertTrue(SettingsSchema::has('reservations'));
        $this->assertFalse(SettingsSchema::has('nope'));
    }

    public function test_a_valid_section_comes_back_typed_and_unknown_keys_are_dropped(): void
    {
        $input = ['length' => '150', 'first' => '13:00', 'last' => '00:30', 'slot' => '30', 'ahead' => '90', 'hold' => 0, 'junk' => 'x'];
        $this->assertSame([self::GOOD, []], SettingsSchema::validate('reservations', $input));
    }

    /** @return array<string, array{0: string, 1: mixed, 2: string}> */
    public static function refusals(): array
    {
        return [
            'choice not offered' => ['length', 100, 'invalid'],
            'choice as junk' => ['slot', 'soon', 'invalid'],
            'time with seconds' => ['first', '12:00:00', 'invalid'],
            'time out of range' => ['last', '24:00', 'invalid'],
            'time with a newline' => ['first', "12:00\n", 'invalid'],
            'time not a string' => ['first', 1200, 'invalid'],
            'int below' => ['ahead', 0, 'too_small'],
            'int above' => ['ahead', 366, 'too_large'],
            'int as a float' => ['hold', 1.5, 'invalid'],
            'int negative string' => ['hold', '-1', 'invalid'],
            'int as an array' => ['hold', [15], 'invalid'],
            'empty' => ['hold', '', 'required'],
            'null' => ['hold', null, 'required'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_bad_field_is_refused_by_name(string $field, mixed $value, string $code): void
    {
        [$values, $errors] = SettingsSchema::validate('reservations', [$field => $value] + self::GOOD);
        $this->assertSame([$field => $code], $errors);
        $this->assertArrayNotHasKey($field, $values);
    }

    public function test_a_missing_field_is_required(): void
    {
        $input = self::GOOD;
        unset($input['slot']);
        $this->assertSame(['slot' => 'required'], SettingsSchema::validate('reservations', $input)[1]);
    }

    public function test_a_stored_row_resolves_field_by_field_to_valid_values(): void
    {
        // A field missing from the row (added later) and a value that no longer passes both read as the default.
        $stored = ['length' => 180, 'first' => 'noon', 'ahead' => 9999, 'gone' => 1];
        $this->assertSame(
            ['length' => 180, 'first' => '12:00', 'last' => '23:00', 'slot' => 15, 'ahead' => 60, 'hold' => 15],
            SettingsSchema::resolve('reservations', $stored)
        );
    }
}
