<?php

declare(strict_types=1);

namespace Domain\Enums;

enum RecipeKind: string
{
    case dish = 'dish';
    case prep = 'prep';
}
