<?php

declare(strict_types=1);

namespace Application\Actions\ShoppingListsApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\ShoppingList;
use Domain\Entities\ShoppingListEntry;
use Domain\Repositories\ShoppingListsRepository;
use Domain\Repositories\SuppliesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * `POST /shopping-lists-app/api/list` (spec 2026-11-04 §Builder-check 4): the whole-list save. Body
 * `{entries: [{supplyId, quantity}], notes, date}`; the answer is the refreshed {@see ListData::payload()}.
 *
 *  - `date` is the active date the client believes it is editing. The server re-derives the active date from its
 *    own Athens clock ({@see ShoppingListSupport::activeDate()}) and, on a mismatch, writes NOTHING and answers
 *    409 `conflict` with `fields.activeDate`: the client re-reads and rolls onto the new list.
 *  - Otherwise the active list is get-or-created, its note set, its entries CLEARED AND REWRITTEN (a second save
 *    replaces, never appends), and each entry's `unit_cost` re-snapshotted from the supply's CURRENT price.
 *  - An unknown or inactive supply id is skipped, not an error. A quantity that is not a number, or rounds
 *    (to 3 decimals) to 0 or below, omits the entry; the same supply twice keeps its LAST quantity. A quantity
 *    over {@see ShoppingListSupport::MAX_QUANTITY} is a typo: 422, nothing written.
 *
 * Two saves can race on the unique `shopping_lists.date`, so the write runs in a transaction that first takes a
 * `pg_advisory_xact_lock`; the second save then finds the list the first committed. The clock is read AFTER the
 * lock is held, so a save that waited across noon is judged by the date it actually writes.
 */
final class SaveList
{
    public const MESSAGE_ROLLED_OVER = 'Η λίστα άλλαξε ημερομηνία. Φορτώθηκε η νέα λίστα.';
    /** The largest value a PostgreSQL integer key can hold. */
    private const MAX_SUPPLY_ID = 2147483647;

    public const MESSAGE_TOO_BIG = 'Η ποσότητα είναι υπερβολικά μεγάλη';

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        private EntityManager $em,
        private ShoppingListsRepository $lists,
        private SuppliesRepository $supplies,
        private ListData $data,
        private ?Closure $clock = null,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $entries = $this->parseEntries($body['entries'] ?? []);
        if ($entries === null) {
            return JsonResponse::error($response, 422, 'validation', self::MESSAGE_TOO_BIG, ['entries' => self::MESSAGE_TOO_BIG]);
        }
        $notes = is_string($body['notes'] ?? null) ? trim($body['notes']) : '';
        $date = is_string($body['date'] ?? null) ? $body['date'] : '';

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('SELECT pg_advisory_xact_lock(?, 0)', [ShoppingListSupport::LOCK_NAMESPACE]);
            $now = HoursSupport::athens($this->clock === null ? ShoppingListSupport::now() : ($this->clock)());
            $active = ShoppingListSupport::activeDate($now);

            if ($date !== $active->format('Y-m-d')) {
                $connection->rollBack();

                return JsonResponse::error($response, 409, 'conflict', self::MESSAGE_ROLLED_OVER, ['activeDate' => $active->format('Y-m-d')]);
            }

            $this->write($active, $now, $entries, $notes);
            $this->em->flush();
            $connection->commit();
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }

        return JsonResponse::ok($response, $this->data->payload($now));
    }

    /** @param array<int, float> $entries supply id => quantity */
    private function write(DateTimeImmutable $active, DateTimeImmutable $now, array $entries, string $notes): void
    {
        $list = $this->lists->findByDate($active);
        if ($list === null) {
            $list = new ShoppingList();
            $list->setDate($active);
            $list->setCreatedAt($now);
            $this->em->persist($list);
        }

        $list->setUpdatedAt($now);
        $list->setNotes($notes !== '' ? $notes : null);
        $list->clearEntries();

        foreach ($entries as $supplyId => $quantity) {
            $supply = $this->supplies->find($supplyId);
            if ($supply === null || !$supply->getIsActive()) {
                continue;
            }

            $entry = new ShoppingListEntry();
            $entry->setShoppingList($list);
            $entry->setSupply($supply);
            $entry->setQuantity($quantity);
            $entry->setUnitCost($supply->getPrice());
            $list->addEntry($entry);
        }
    }

    /**
     * @return array<int, float>|null supply id => quantity, in body order; null when a quantity is over the cap
     */
    private function parseEntries(mixed $raw): ?array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (!is_array($row) || !is_numeric($row['supplyId'] ?? null) || !is_numeric($row['quantity'] ?? null)) {
                continue;
            }

            $quantity = round((float) $row['quantity'], 3);
            if (!is_finite($quantity)) {
                continue;
            }
            if ($quantity > ShoppingListSupport::MAX_QUANTITY) {
                return null;
            }

            // supplies.id is a 32-bit integer: anything outside 1..2147483647 cannot name a supply,
            // and handing it to find() would make Postgres throw 22003 and 500 the whole save.
            $rawId = (float) $row['supplyId'];
            if ($rawId < 1 || $rawId > self::MAX_SUPPLY_ID) {
                continue;
            }
            $supplyId = (int) $rawId;

            if ($quantity <= 0) {
                unset($out[$supplyId]);
                continue;
            }

            $out[$supplyId] = $quantity;
        }

        return $out;
    }
}
