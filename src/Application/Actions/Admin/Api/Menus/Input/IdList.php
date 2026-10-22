<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class IdList
{
    /** Distinct positive ints from a JSON list of ints or digit strings; null when the shape is wrong. @return ?list<int> */
    public static function parse(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_int($v) && $v > 0) {
                $out[] = $v;
            } elseif (is_string($v) && ctype_digit($v) && (int) $v > 0) {
                $out[] = (int) $v;
            } else {
                return null;
            }
        }
        return array_values(array_unique($out));
    }
}
