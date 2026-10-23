<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Domain\Entities\SupplyPriceHistory;
use Domain\Enums\RecipeKind;
use Domain\Services\RecipeCostService;
use Tests\Support\DatabaseTestCase;

final class RecipeCostServiceTest extends DatabaseTestCase
{
    private function supply(float $price, ?string $baseUnit, ?float $baseQuantity): Supply
    {
        $group = SupplyEntitiesTest::makeGroup($this->em, 'Group ' . bin2hex(random_bytes(3)));
        $supply = SupplyEntitiesTest::makeSupply($this->em, $group, 'Supply ' . bin2hex(random_bytes(3)), $price);
        $supply->setBaseUnit($baseUnit);
        $supply->setBaseQuantity($baseQuantity);
        return $supply;
    }

    private function service(): RecipeCostService
    {
        return new RecipeCostService();
    }

    /** @param array{ingredientId: ?int, kind: string}[] $problems */
    private function kinds(array $problems): array
    {
        return array_map(fn(array $p) => $p['kind'], $problems);
    }

    public function test_a_supply_line_uses_price_divided_by_base_quantity(): void
    {
        $eggs = $this->supply(9.0, 'pc', 30.0);
        $flour = $this->supply(10.0, 'g', 1000.0);
        $omelette = RecipeEntitiesTest::makeRecipe($this->em, 'Omelette', RecipeKind::dish, 1.0, 'portion');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $omelette, $eggs, null, 2.0, 'pc');
        $batter = RecipeEntitiesTest::makeRecipe($this->em, 'Batter', RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $batter, $flour, null, 200.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($omelette);
        $this->assertEqualsWithDelta(0.6, $cost->lines[$line->getId()]['cost'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $cost->lines[$line->getId()]['shareOfBatch'], 1e-9);
        $this->assertEqualsWithDelta(0.6, $cost->batch, 1e-9);
        $this->assertSame([], $cost->problems);

        $batterCost = $this->service()->costOf($batter);
        $this->assertEqualsWithDelta(2.0, $batterCost->batch, 1e-9);
        $this->assertEqualsWithDelta(0.002, $batterCost->perUnit, 1e-9);
    }

    public function test_the_ingredient_unit_label_never_changes_a_cost(): void
    {
        $flour = $this->supply(10.0, 'g', 1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Stale label', RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $flour, null, 200.0, 'kg');
        $this->em->flush();

        $this->assertEqualsWithDelta(2.0, $this->service()->costOf($recipe)->batch, 1e-9);
    }

    public function test_costs_zero_and_reports_a_missing_base_quantity(): void
    {
        $unknown = $this->supply(10.0, 'g', null);
        $good = $this->supply(10.0, 'g', 1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Half known', RecipeKind::dish, 1.0, 'portion');
        $bad = RecipeEntitiesTest::makeIngredient($this->em, $recipe, $unknown, null, 100.0, 'g');
        $ok = RecipeEntitiesTest::makeIngredient($this->em, $recipe, $good, null, 100.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($recipe);
        $this->assertSame(0.0, $cost->lines[$bad->getId()]['cost']);
        $this->assertEqualsWithDelta(1.0, $cost->lines[$ok->getId()]['cost'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $cost->batch, 1e-9);
        $this->assertEqualsWithDelta(1.0, $cost->lines[$ok->getId()]['shareOfBatch'], 1e-9);
        $this->assertSame([['ingredientId' => $bad->getId(), 'kind' => 'missing_base_quantity']], $cost->problems);
    }

    public function test_a_preparation_nested_two_deep(): void
    {
        // A: 1000 g costing 4.0 a batch (400 g of a 10.0 per 1000 g supply).
        $stock = $this->supply(10.0, 'g', 1000.0);
        $a = RecipeEntitiesTest::makeRecipe($this->em, 'A', RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $a, $stock, null, 400.0, 'g');
        // B: 2000 g, uses 100 g of A -> 100 * 4.0 / 1000 = 0.4 a batch.
        $b = RecipeEntitiesTest::makeRecipe($this->em, 'B', RecipeKind::prep, 2000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $b, null, $a, 100.0, 'g');
        // C: uses 200 g of B -> 200 * 0.4 / 2000 = 0.04 a batch.
        $c = RecipeEntitiesTest::makeRecipe($this->em, 'C', RecipeKind::dish, 1.0, 'portion');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $c, null, $b, 200.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($c);
        $this->assertEqualsWithDelta(0.04, $cost->batch, 1e-5);
        $this->assertEqualsWithDelta(0.04, $cost->perUnit, 1e-5);
        $this->assertEqualsWithDelta(0.04, $cost->lines[$line->getId()]['cost'], 1e-5);
        $this->assertEqualsWithDelta(0.4, $this->service()->costOf($b)->batch, 1e-9);
        $this->assertSame([], $cost->problems);
    }

    public function test_reports_a_cycle_instead_of_recursing(): void
    {
        $stock = $this->supply(10.0, 'g', 1000.0);
        $a = RecipeEntitiesTest::makeRecipe($this->em, 'Loop A', RecipeKind::prep, 1000.0, 'g');
        $b = RecipeEntitiesTest::makeRecipe($this->em, 'Loop B', RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $a, $stock, null, 100.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $a, null, $b, 100.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $b, null, $a, 100.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($a);
        $this->assertEqualsWithDelta(1.0, $cost->batch, 1e-9);
        $this->assertTrue(is_finite($cost->perUnit));
        $this->assertContains('cycle', $this->kinds($cost->problems));
    }

    public function test_reports_a_missing_record(): void
    {
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Orphan line', RecipeKind::dish, 1.0, 'portion');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $recipe, null, null, 5.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($recipe);
        $this->assertSame(0.0, $cost->lines[$line->getId()]['cost']);
        $this->assertSame(0.0, $cost->batch);
        $this->assertSame([['ingredientId' => $line->getId(), 'kind' => 'missing_record']], $cost->problems);
    }

    public function test_zero_yield_gives_zero_per_unit(): void
    {
        $stock = $this->supply(10.0, 'g', 1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'No yield', RecipeKind::prep, 0.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $stock, null, 300.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($recipe);
        $this->assertEqualsWithDelta(3.0, $cost->batch, 1e-9);
        $this->assertSame(0.0, $cost->perUnit);
        $this->assertContains('zero_yield', $this->kinds($cost->problems));
    }

    /**
     * A yield small enough that batch / yield overflows a float gives INF, which JSON_THROW_ON_ERROR
     * refuses to encode — every read of such a recipe would throw. The API now floors the yield, so
     * only data that predates this branch can hold one; it is reported like a zero yield.
     */
    public function test_a_yield_too_small_to_divide_by_is_reported_not_returned_as_inf(): void
    {
        $stock = $this->supply(10.0, 'g', 1000.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Tiny yield', RecipeKind::prep, 1.0E-308, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $stock, null, 300.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($recipe);
        $this->assertEqualsWithDelta(3.0, $cost->batch, 1e-9);
        $this->assertSame(0.0, $cost->perUnit);
        $this->assertContains('zero_yield', $this->kinds($cost->problems));
        $this->assertIsString(json_encode($cost->perUnit, JSON_THROW_ON_ERROR));
    }

    public function test_a_dated_cost_uses_the_price_at_that_date(): void
    {
        $stock = $this->supply(5.0, 'g', 1000.0);
        $history = new SupplyPriceHistory();
        $history->setSupply($stock);
        $history->setPrice(2.0);
        $history->setValidFrom(new DateTimeImmutable('2026-01-01'));
        $this->em->persist($history);
        $stock->getPriceHistory()->add($history);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Dated', RecipeKind::dish, 1.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $stock, null, 500.0, 'g');
        $this->em->flush();

        $this->assertEqualsWithDelta(1.0, $this->service()->costOf($recipe, new DateTimeImmutable('2026-02-01'))->batch, 1e-9);
        $this->assertEqualsWithDelta(2.5, $this->service()->costOf($recipe)->batch, 1e-9);
    }

    public function test_a_preparation_used_on_two_lines_is_not_a_cycle(): void
    {
        $stock = $this->supply(10.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, 'Shared prep', RecipeKind::prep, 1000.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $prep, $stock, null, 400.0, 'g'); // batch 4.0
        $dish = RecipeEntitiesTest::makeRecipe($this->em, 'Diamond', RecipeKind::dish, 1.0, 'portion');
        $first = RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 100.0, 'g');
        $second = RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 50.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($dish);
        $this->assertEqualsWithDelta(0.4, $cost->lines[$first->getId()]['cost'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $cost->lines[$second->getId()]['cost'], 1e-9);
        $this->assertEqualsWithDelta(0.6, $cost->batch, 1e-9);
        $this->assertSame([], $cost->problems);
    }

    public function test_a_nested_problem_is_attributed_to_the_line_using_the_preparation(): void
    {
        $stock = $this->supply(10.0, 'g', 1000.0);
        $prep = RecipeEntitiesTest::makeRecipe($this->em, 'No yield prep', RecipeKind::prep, 0.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $prep, $stock, null, 300.0, 'g');
        $dish = RecipeEntitiesTest::makeRecipe($this->em, 'Healthy dish', RecipeKind::dish, 2.0, 'portion');
        $good = RecipeEntitiesTest::makeIngredient($this->em, $dish, $stock, null, 100.0, 'g');
        $line = RecipeEntitiesTest::makeIngredient($this->em, $dish, null, $prep, 50.0, 'g');
        $this->em->flush();

        $cost = $this->service()->costOf($dish);
        $this->assertSame([['ingredientId' => $line->getId(), 'kind' => 'nested_problem']], $cost->problems);
        $this->assertSame(0.0, $cost->lines[$line->getId()]['cost']);
        $this->assertEqualsWithDelta(1.0, $cost->batch, 1e-9);
        $this->assertEqualsWithDelta(0.5, $cost->perUnit, 1e-9);
        $this->assertArrayHasKey($good->getId(), $cost->lines);
        // The preparation's own result keeps its own problem.
        $this->assertSame([['ingredientId' => null, 'kind' => 'zero_yield']], $this->service()->costOf($prep)->problems);
    }

    public function test_get_food_cost_returns_the_batch_cost(): void
    {
        $flour = $this->supply(10.0, 'g', 1000.0);
        $eggs = $this->supply(9.0, 'pc', 30.0);
        $recipe = RecipeEntitiesTest::makeRecipe($this->em, 'Two lines', RecipeKind::dish, 4.0, 'portion');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $flour, null, 200.0, 'g');
        RecipeEntitiesTest::makeIngredient($this->em, $recipe, $eggs, null, 2.0, 'pc');
        $this->em->flush();

        $this->assertEqualsWithDelta(2.6, $recipe->getFoodCost(), 1e-9);
        $this->assertSame($this->service()->costOf($recipe)->batch, $recipe->getFoodCost());
        // The report divides the batch cost by the yield to get a per-portion figure.
        $this->assertEqualsWithDelta(0.65, $recipe->getFoodCost() / $recipe->getYield(), 1e-9);
    }
}
