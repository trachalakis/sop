<?php

declare(strict_types=1);

namespace Application\Services\Settings;

/**
 * What a restaurant-wide setting IS: every stored section, its fields, each field's type, bounds and default.
 * Pure (no database, no clock). {@see SettingsStore} reads and writes through it, so a value that reaches a reader
 * has always passed these rules.
 *
 * TO ADD A SECTION OR A FIELD: add it to {@see SECTIONS}. Nothing else on the server changes -- the store, the API
 * and the page props pick it up, a field missing from a stored row reads as its default, and no migration is needed
 * (a section is one JSON row). The Settings page then needs the field on a card whose group is the section's name.
 *
 * Field types:
 *   ['int', min, max, default]         a whole number within [min, max]
 *   ['choice', [options], default]     one of the listed whole numbers or strings
 *   ['time', default]                  a wall-clock 'HH:MM' (00:00-23:59)
 *   ['bool', default]
 *   ['string', maxLength, default]     trimmed text of at most maxLength characters
 *
 * Refusals are machine keys, one per field: required | invalid | too_small | too_large | too_long.
 */
final class SettingsSchema
{
    public const SECTIONS = [
        // Read by nothing yet (2026-12-13): the Reservations app still uses its own constants.
        'reservations' => [
            'length' => ['choice', [90, 120, 150, 180], 120],   // minutes a new booking lasts
            'first' => ['time', '12:00'],                        // the earliest time a booking can be made for
            'last' => ['time', '23:00'],                         // the latest; may be past midnight (e.g. 00:30)
            'slot' => ['choice', [15, 30, 60], 15],              // minutes between offered booking times
            'ahead' => ['int', 1, 365, 60],                      // days ahead a booking can be taken
            'hold' => ['int', 0, 240, 15],                       // minutes a table is held past the booking time
        ],
    ];

    /** @return list<string> */
    public static function sections(): array
    {
        return array_keys(self::SECTIONS);
    }

    public static function has(string $section): bool
    {
        return isset(self::SECTIONS[$section]);
    }

    /** @return array<string, mixed> */
    public static function defaults(string $section): array
    {
        return array_map(static fn(array $field): mixed => $field[count($field) - 1], self::SECTIONS[$section]);
    }

    /**
     * A whole section as a client sent it: every field is required, unknown keys are ignored.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} the clean values and the refusals by field
     */
    public static function validate(string $section, array $input): array
    {
        $values = [];
        $errors = [];
        foreach (self::SECTIONS[$section] as $name => $field) {
            if (!array_key_exists($name, $input) || $input[$name] === null || $input[$name] === '') {
                $errors[$name] = 'required';
                continue;
            }
            [$value, $error] = self::clean($field, $input[$name]);
            if ($error !== null) {
                $errors[$name] = $error;
            } else {
                $values[$name] = $value;
            }
        }

        return [$values, $errors];
    }

    /**
     * A stored row as a reader gets it: each field's stored value when it still passes today's rules, else its
     * default -- so a rule tightened later, or a field added later, never hands a reader a bad or missing value.
     *
     * @return array<string, mixed>
     */
    public static function resolve(string $section, array $stored): array
    {
        $values = self::defaults($section);
        foreach (self::SECTIONS[$section] as $name => $field) {
            if (!array_key_exists($name, $stored)) {
                continue;
            }
            [$value, $error] = self::clean($field, $stored[$name]);
            if ($error === null) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /** @return array{0: mixed, 1: ?string} the clean value, or null and the refusal */
    private static function clean(array $field, mixed $raw): array
    {
        switch ($field[0]) {
            case 'int':
                $n = self::wholeNumber($raw);
                if ($n === null) {
                    return [null, 'invalid'];
                }

                return $n < $field[1] ? [null, 'too_small'] : ($n > $field[2] ? [null, 'too_large'] : [$n, null]);
            case 'choice':
                foreach ($field[1] as $option) {
                    if ($raw === $option || (is_int($option) && self::wholeNumber($raw) === $option)) {
                        return [$option, null];
                    }
                }

                return [null, 'invalid'];
            case 'time':
                return is_string($raw) && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $raw) === 1 ? [$raw, null] : [null, 'invalid'];
            case 'bool':
                return is_bool($raw) ? [$raw, null] : [null, 'invalid'];
            case 'string':
                if (!is_string($raw)) {
                    return [null, 'invalid'];
                }
                $text = trim($raw);

                return mb_strlen($text) > $field[1] ? [null, 'too_long'] : [$text, null];
        }

        throw new \LogicException('Unknown settings field type: ' . $field[0]);
    }

    /** An int, or a string of digits (what a form field sends); anything else -- floats, signs, junk -- is null. */
    private static function wholeNumber(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw;
        }

        return is_string($raw) && preg_match('/\A\d{1,9}\z/', $raw) === 1 ? (int) $raw : null;
    }
}
