<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Supplies\Input\SupplyInput;
use Application\Http\JsonResponse;
use Application\Serializers\SupplySerializer;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\SupplyPriceHistory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateSupply
{
    private const DUPLICATE = 'Υπάρχει ήδη προμήθεια με αυτό το όνομα';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $supply = $this->support->supplies()->find((int) ($args['id'] ?? 0));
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

        $oldPrice = $supply->getPrice();
        $errors = SupplyInput::apply($supply, $data, $this->support);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        // History rows hold the price that was replaced. Only when both prices are known (> 0): a 0 price
        // means "unknown", and a row holding it would show a bogus "previous price".
        if (array_key_exists('price', $data) && abs($data['price'] - $oldPrice) > 0.000001 && $data['price'] > 0 && $oldPrice > 0) {
            $history = new SupplyPriceHistory();
            $history->setSupply($supply);
            $history->setPrice($oldPrice);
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
}
