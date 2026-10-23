<?php

declare(strict_types=1);

namespace Domain\Services;

/**
 * The rolled-up cost of one recipe.
 *
 * `batch` is the cost of the whole batch (the yield), `perUnit` the cost of one yield unit.
 * `lines` maps ingredient id to its cost and its share of the batch; `problems` lists what could
 * not be costed, with `kind` one of missing_base_quantity, missing_record, cycle, zero_yield or
 * nested_problem. Every problem's ingredientId (null only for this recipe's own zero_yield) is a key
 * of `lines`; trouble inside a nested recipe is reported as nested_problem on the line using it
 * (or as cycle when that line leads into a cycle).
 */
final class RecipeCost
{
    /**
     * @param array<int, array{cost: float, shareOfBatch: float}> $lines
     * @param list<array{ingredientId: ?int, kind: string}> $problems
     */
    public function __construct(
        public readonly float $batch,
        public readonly float $perUnit,
        public readonly array $lines,
        public readonly array $problems,
    ) {
    }
}
