<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Extra;
use Domain\Entities\OptionGroup;

final class OptionGroupSerializer
{
    public static function toArray(OptionGroup $group): array
    {
        $choices = [];
        foreach ($group->getChoices() as $choice) {
            /** @var Extra $choice */
            $choices[] = ['id' => $choice->getId(), 'name' => $choice->getName(), 'price' => (float) $choice->getPrice(), 'position' => $choice->getPosition()];
        }
        return [
            'id' => $group->getId(),
            'title' => $group->getTitle(),
            'isRequired' => $group->getIsRequired(),
            'maxChoices' => $group->getMaxChoices(),
            'position' => $group->getPosition(),
            'choices' => $choices,
        ];
    }

    public static function collection(iterable $groups): array
    {
        $out = [];
        foreach ($groups as $group) {
            $out[] = self::toArray($group);
        }
        return $out;
    }
}
