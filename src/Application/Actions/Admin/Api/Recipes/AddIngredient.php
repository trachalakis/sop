<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Actions\Admin\Api\Recipes\Input\IngredientInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Domain\Entities\Recipe;
use Domain\Entities\Supply;
use Domain\Enums\RecipeKind;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AddIngredient
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $recipe = $this->support->recipeOr404(RouteId::of($args));
        if ($recipe === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η συνταγή δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $errors = [];
        $kind = $body['kind'] ?? null;
        if (!in_array($kind, ['supply', 'preparation'], true)) {
            $errors['kind'] = 'Επιλέξτε προμήθεια ή παρασκεύασμα';
        }
        $refId = IngredientInput::id($body['refId'] ?? null);
        if ($refId === null) {
            $errors['refId'] = 'Επιλέξτε το υλικό';
        }
        $quantity = null;
        if (array_key_exists('quantity', $body)) {
            $quantity = IngredientInput::quantity($body['quantity']);
            if ($quantity === null) {
                $errors['quantity'] = IngredientInput::QUANTITY_MESSAGE;
            }
        }

        $supply = null;
        $preparation = null;
        if ($errors === []) {
            if ($kind === 'supply') {
                [$supply, $error] = $this->resolveSupply($refId);
            } else {
                [$preparation, $error] = $this->resolvePreparation($recipe, $refId);
            }
            if ($error !== null) {
                $errors['refId'] = $error;
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        // The unit comes from what the line points at, never from the request.
        $unit = $supply !== null ? (string) $supply->getBaseUnit() : $preparation->getYieldUnit();
        $ingredient = new Ingredient();
        $ingredient->setRecipe($recipe);
        $ingredient->setSupply($supply);
        $ingredient->setPreparation($preparation);
        $ingredient->setUnit($unit);
        $ingredient->setQuantity($quantity ?? IngredientInput::defaultQuantity($unit));
        $recipe->getIngredients()->add($ingredient);
        $this->support->em()->persist($ingredient);
        // The cost service keys on ids: the new row needs its id before the recipe is costed.
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($recipe), 201);
    }

    /** @return array{0: ?Supply, 1: ?string} the supply, or the reason it cannot be used */
    private function resolveSupply(int $id): array
    {
        $supply = $this->support->supplies()->find($id);
        if ($supply === null || !$supply->getIsActive()) {
            return [null, 'Η προμήθεια δεν βρέθηκε'];
        }
        if ($supply->getBaseUnit() === null) {
            return [null, 'Ορίστε πρώτα το περιεχόμενο της μονάδας της προμήθειας (Προμήθειες)'];
        }
        return [$supply, null];
    }

    /** @return array{0: ?Recipe, 1: ?string} the preparation, or the reason it cannot be used */
    private function resolvePreparation(Recipe $recipe, int $id): array
    {
        $preparation = $this->support->recipes()->find($id);
        if ($preparation === null) {
            return [null, 'Το παρασκεύασμα δεν βρέθηκε'];
        }
        if ($preparation->getId() === $recipe->getId()) {
            return [null, 'Μια συνταγή δεν μπορεί να περιέχει τον εαυτό της'];
        }
        if ($preparation->getKind() !== RecipeKind::prep) {
            return [null, 'Μόνο ένα παρασκεύασμα μπορεί να χρησιμοποιηθεί ως υλικό'];
        }
        // Adding P to R makes R use P, so it loops when P already leads back to R through any chain of preparations.
        $path = $this->pathTo($preparation, $recipe, $seen);
        if ($path !== null) {
            $names = array_map(fn(Recipe $r) => '«' . ($r->getName() ?? '#' . $r->getId()) . '»', [$recipe, ...$path]);
            return [null, 'Κυκλική εξάρτηση: ' . implode(' → ', $names)];
        }
        return [$preparation, null];
    }

    /**
     * The chain of recipes leading from $from down to $target through preparations, both ends included,
     * or null when $from does not use $target at any depth.
     *
     * @param array<int, true>|null $seen recipes already searched (shared preparations are walked once)
     * @return Recipe[]|null
     */
    private function pathTo(Recipe $from, Recipe $target, ?array &$seen): ?array
    {
        $seen ??= [];
        if ($from->getId() === $target->getId()) {
            return [$from];
        }
        if (isset($seen[$from->getId()])) {
            return null;
        }
        $seen[$from->getId()] = true;
        foreach ($from->getIngredients() as $line) {
            $next = $line->getPreparation();
            if ($next === null) {
                continue;
            }
            $path = $this->pathTo($next, $target, $seen);
            if ($path !== null) {
                return [$from, ...$path];
            }
        }
        return null;
    }
}
