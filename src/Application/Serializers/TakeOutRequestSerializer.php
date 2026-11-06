<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Actions\UsersApp\Api\HoursSupport;
use Domain\Entities\TakeOutRequest;

/**
 * The one shaping of an online take-away request as JSON, shared by the legacy `GET /take-out/requests/pending` and
 * the new `GET /take-out/api/data` so the two cannot drift. `createdAt` is ISO 8601 with the Athens offset here; the
 * legacy action overrides it with its historical `Y-m-d H:i:s`.
 */
final class TakeOutRequestSerializer
{
    public static function row(TakeOutRequest $request): array
    {
        $entries = [];
        foreach ($request->getEntries() as $entry) {
            $extras = [];
            foreach ($entry->getExtras() as $extra) {
                $extras[] = $extra->getName();
            }
            $entries[] = [
                'name' => $entry->getMenuItem()->getTranslation('el')?->getName() ?? '',
                'quantity' => $entry->getQuantity(),
                'extras' => $extras,
                'price' => $entry->getPrice(),
            ];
        }

        return [
            'id' => $request->getId(),
            'createdAt' => HoursSupport::iso($request->getCreatedAt()),
            'customerName' => $request->getCustomerName(),
            'customerPhone' => $request->getCustomerPhone(),
            'notes' => $request->getNotes(),
            'entries' => $entries,
            'total' => $request->getTotal(),
        ];
    }
}
