<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

final class TableInput
{
    public const NAME_MAX = 64;

    /** @return array{name?: string, isActive?: bool, errors: array<string,string>} */
    public static function parse(array $body): array
    {
        $out = ['errors' => []];

        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                $out['errors']['name'] = 'Δώστε ένα όνομα στο τραπέζι';
            } elseif (mb_strlen($name) > self::NAME_MAX) {
                $out['errors']['name'] = sprintf('Το όνομα δεν μπορεί να ξεπερνά τους %d χαρακτήρες', self::NAME_MAX);
            } else {
                $out['name'] = $name;
            }
        }

        if (array_key_exists('isActive', $body)) {
            $out['isActive'] = filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    public static function duplicateMessage(): string
    {
        return 'Υπάρχει ήδη τραπέζι με αυτό το όνομα';
    }

    public static function clearCache(): void
    {
        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }
}
