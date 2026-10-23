<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Supplies\Input\SupplyInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Application\Serializers\SupplySerializer;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Supply;
use Domain\Entities\SupplyPriceHistory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateSupply
{
    private const DUPLICATE = 'Υπάρχει ήδη προμήθεια με αυτό το όνομα';
    private const USED_IN_RECIPES = 'Η προμήθεια χρησιμοποιείται σε συνταγές — αλλάξτε πρώτα εκεί';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $supply = $this->support->supplies()->find(RouteId::of($args));
        if ($supply === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η προμήθεια δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = SupplyInput::parse($body, false);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $data = $parsed['data'];
        if (array_key_exists('name', $data)) {
            $other = $this->support->supplies()->findOneBy(['name' => $data['name']]);
            if ($other !== null && $other->getId() !== $supply->getId()) {
                return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
            }
        }

        if ($this->changesBaseUnitUnderRecipes($supply, $data)) {
            return JsonResponse::error($response, 409, 'conflict', self::USED_IN_RECIPES);
        }

        $oldPrice = $supply->getPrice();
        $errors = SupplyInput::apply($supply, $data, $this->support);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        // A history row means "this price is valid from valid_from" (what Supply::getPriceAt() reads), so
        // every change of price records the NEW price, including 0 -> positive.
        if (array_key_exists('price', $data) && abs($data['price'] - $oldPrice) > 0.000001) {
            $history = new SupplyPriceHistory();
            $history->setSupply($supply);
            $history->setPrice($data['price']);
            $history->setValidFrom(new DateTimeImmutable());
            $this->support->em()->persist($history);
        }
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        $previous = $this->support->supplies()->previousPrices()[$supply->getId()] ?? null;
        return JsonResponse::ok($response, ['supply' => SupplySerializer::toArray($supply, $previous)]);
    }

    /**
     * Recipe lines hold quantities in the supply's base unit, so the unit may not move away from what
     * those lines say. Only the units already in use count: a pack size cleared by a purchase-unit change
     * can be set again to the unit the lines are in, and a purchase-unit change that would default the
     * base unit to something else is refused like an explicit change. Clearing the pack size along with a
     * purchase-unit change is allowed (the lines then report a missing pack size). Rescaling the quantity
     * is always allowed.
     */
    private function changesBaseUnitUnderRecipes(Supply $supply, array $data): bool
    {
        $base = SupplyInput::resolveBase($supply, $data);
        if (!array_key_exists('baseUnit', $data) && !$base['purchaseUnitChanged']) {
            return false;
        }
        $inUse = $this->support->supplies()->ingredientUnits($supply->getId());
        if ($inUse === []) {
            return false;
        }
        if ($base['unit'] === null) {
            return !$base['purchaseUnitChanged'] && $supply->getBaseUnit() !== null;
        }
        return $inUse !== [$base['unit']];
    }
}
