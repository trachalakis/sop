<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class OptionGroupsInput
{
    public const MAX_CHOICES = 10;

    /** @return array{groups: list<array>, error: ?string} */
    public static function parse(mixed $raw): array
    {
        if (!is_array($raw)) {
            return ['groups' => [], 'error' => 'Αναμενόταν λίστα ομάδων επιλογών'];
        }
        $groups = [];
        foreach (array_values($raw) as $i => $g) {
            if (!is_array($g)) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα %d δεν είναι έγκυρη', $i + 1)];
            }
            if (isset($g['title']) && !is_scalar($g['title'])) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα %d χρειάζεται όνομα (έως 128 χαρακτήρες)', $i + 1)];
            }
            $title = trim((string) ($g['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 128) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα %d χρειάζεται όνομα (έως 128 χαρακτήρες)', $i + 1)];
            }
            $choices = [];
            foreach (is_array($g['choices'] ?? null) ? $g['choices'] : [] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                if (isset($c['name']) && !is_scalar($c['name'])) {
                    return ['groups' => [], 'error' => sprintf('Η ομάδα %d έχει μη έγκυρη επιλογή', $i + 1)];
                }
                $name = trim((string) ($c['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                if (mb_strlen($name) > 128) {
                    return ['groups' => [], 'error' => sprintf('Η επιλογή «%s» είναι πολύ μεγάλη', mb_substr($name, 0, 20))];
                }
                $price = $c['price'] ?? 0;
                // A choice may take money OFF the item («μισή μερίδα» −3,50, «Take away» −0,50): 15 live extras do,
                // and refusing them made their items unsaveable, since every save resends the whole list.
                if (!is_numeric($price) || !is_finite((float) $price) || abs((float) $price) > 100000) {
                    return ['groups' => [], 'error' => sprintf('Η επιλογή «%s» έχει μη έγκυρη τιμή', $name)];
                }
                $choices[] = ['name' => $name, 'price' => round((float) $price, 2)];
            }
            if ($choices === []) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα «%s» χρειάζεται τουλάχιστον μία επιλογή', $title)];
            }
            $max = $g['maxChoices'] ?? 1;
            if (!is_numeric($max) || (int) $max < 1 || (int) $max > self::MAX_CHOICES) {
                return ['groups' => [], 'error' => sprintf('Η ομάδα «%s»: οι μέγιστες επιλογές πρέπει να είναι 1–%d', $title, self::MAX_CHOICES)];
            }
            $groups[] = [
                'title' => $title,
                'isRequired' => filter_var($g['isRequired'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'maxChoices' => min((int) $max, count($choices)),
                'choices' => $choices,
            ];
        }
        return ['groups' => $groups, 'error' => null];
    }
}
