<?php

declare(strict_types=1);

namespace Application\Services\Orders;

use Application\Actions\OrdersApp\Api\MenuData;
use Application\Actions\OrdersApp\Api\SetGuests;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\MenuItem;
use Domain\Entities\Order;
use Domain\Entities\OrderEntry;
use Domain\Entities\OrderEntryExtra;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\User;

/**
 * Turns a validated-in-shape "send a round" body into one {@see OrderEntryGroup} on an order (spec "Rounds").
 *
 * Every line is checked FIRST and nothing is touched until all pass, so a refusal leaves the unit of work clean.
 * Choices are resolved against {@see MenuData::groupsFor()} - the one grouping rule - and carry the server's name and
 * price; nothing priced comes from the body. Timing is 6 for a drink and 1 otherwise. Tracked stock is decremented
 * (below zero allowed, as the legacy writer did); the caller clears APCu when {@see self::$touchedStock} is set.
 */
final class RoundBuilder
{
    public const MAX_LINES = 100;

    public bool $touchedStock = false;

    public function __construct(private EntityManager $em)
    {
    }

    /**
     * @param array<string, mixed> $body `{clientKey, note, lines}` already checked for shape by the action
     * @return array{refusal: array}|array{group: OrderEntryGroup}
     */
    public function build(Order $order, array $body, User $user, DateTimeImmutable $now, string $menuName = MenuData::MENU_NAME): array
    {
        $this->touchedStock = false;
        $errors = [];
        $specs = [];
        foreach (array_values($body['lines']) as $index => $line) {
            $spec = is_array($line) ? $this->check($line, $errors, $index, $menuName) : null;
            if ($spec === null && !isset($errors['lines.' . $index])) {
                $errors['lines.' . $index] = 'Μη έγκυρη γραμμή';
            }
            $specs[] = $spec;
        }
        if ($errors !== []) {
            return ['refusal' => [422, 'validation', 'Μη έγκυρες γραμμές παραγγελίας', $errors]];
        }

        $group = new OrderEntryGroup();
        $group->setCreatedAt($now);
        $group->setNotes((string) ($body['note'] ?? ''));
        $group->setOrder($order);
        $group->setUser($user);
        $group->setClientKey((string) $body['clientKey']);
        $group->setOrderEntries([]);
        $this->em->persist($group);
        self::append($order, 'OrderEntryGroups', $group);

        foreach ($specs as $spec) {
            /** @var MenuItem $item */
            $item = $spec['item'];
            if ($item->getTrackAvailableQuantity()) {
                $item->setAvailableQuantity(($item->getAvailableQuantity() ?? 0) - $spec['quantity']);
                $this->touchedStock = true;
            }

            $entry = new OrderEntry();
            $entry->setOrder($order);
            $entry->setOrderEntryGroup($group);
            $entry->setMenuItem($item);
            $entry->setMenuItemPrice($item->getPrice());
            $entry->setQuantity($spec['quantity']);
            $entry->setFamily($spec['family']);
            $entry->setTiming($item->getIsDrink() ? 6 : 1);
            $entry->setNotes($spec['note']);
            $entry->setIsPaid(false);
            $entry->setDiscount(0.0);
            $entry->setDiscountReason(null);
            $entry->setHeld($spec['hold']);
            $entry->setWeight($spec['weight']);
            $extras = [];
            foreach ($spec['choices'] as $choice) {
                $extra = new OrderEntryExtra();
                $extra->setName($choice['name']);
                $extra->setPrice($choice['price'] / 100);
                $extra->setOrderEntry($entry);
                $extras[] = $extra;
            }
            $entry->setOrderEntryExtras($extras);
            $entry->setOrderEntryCancellations([]);
            $this->em->persist($entry);
            self::append($order, 'OrderEntries', $entry);
            self::append($group, 'OrderEntries', $entry);
        }

        return ['group' => $group];
    }

    /** @param array<string, string> $errors */
    private function check(array $line, array &$errors, int $index, string $menuName): ?array
    {
        $key = 'lines.' . $index;
        $itemId = SetGuests::whole($line['itemId'] ?? null);
        $item = $itemId === null || $itemId < 1 || $itemId > 2147483647 ? null : $this->em->find(MenuItem::class, $itemId);
        if ($item === null || !$this->orderable($item, $menuName)) {
            $errors[$key] = 'Το προϊόν δεν είναι διαθέσιμο';

            return null;
        }

        $quantity = SetGuests::whole($line['quantity'] ?? null);
        if ($quantity === null || $quantity < 1 || $quantity > 99) {
            $errors[$key] = 'Η ποσότητα πρέπει να είναι από 1 έως 99';

            return null;
        }
        $family = SetGuests::whole($line['family'] ?? null);
        if ($family === null || $family < 1 || $family > 99) {
            $errors[$key] = 'Η οικογένεια πρέπει να είναι από 1 έως 99';

            return null;
        }
        $hold = $line['hold'] ?? false;
        if (!is_bool($hold)) {
            $errors[$key] = 'Μη έγκυρη τιμή αναμονής';

            return null;
        }
        $note = $line['note'] ?? '';
        $note = is_string($note) ? trim($note) : null;
        if ($note === null || mb_strlen($note) > 255) {
            $errors[$key] = 'Η σημείωση πρέπει να έχει έως 255 χαρακτήρες';

            return null;
        }

        $weight = null;
        if ($item->getPriceUnit() === 'kg') {
            $weight = SetGuests::whole($line['weight'] ?? null);
            if ($weight === null || $weight < 50 || $weight > 20000) {
                $errors[$key] = 'Το βάρος πρέπει να είναι από 50 έως 20000 γραμμάρια';

                return null;
            }
        }

        $choices = $this->resolveChoices($item, $line['choiceIds'] ?? [], $error);
        if ($choices === null) {
            $errors[$key] = $error;

            return null;
        }

        return ['item' => $item, 'quantity' => $quantity, 'family' => $family, 'hold' => $hold, 'note' => $note, 'weight' => $weight, 'choices' => $choices];
    }

    /** Active, in stock, and on the menu the app serves (an active section of the menu named `$menuName`). */
    private function orderable(MenuItem $item, string $menuName): bool
    {
        $section = $item->getMenuSection();

        return $item->getIsActive() && $item->getInStock()
            && $section->getIsActive() && $section->getMenu()->getName() === $menuName;
    }

    /** @return list<array{name: string, price: int}>|null null with `$error` set */
    private function resolveChoices(MenuItem $item, mixed $ids, ?string &$error): ?array
    {
        if (!is_array($ids) || count($ids) > 200) {
            $error = 'Μη έγκυρες επιλογές';

            return null;
        }
        $groups = MenuData::groupsFor($item);
        $known = [];
        foreach ($groups as $g => $group) {
            foreach ($group['choices'] as $choice) {
                $known[(string) $choice['id']] = [$g, $choice];
            }
        }

        $picked = [];
        $perGroup = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !is_string($id)) {
                $error = 'Μη έγκυρη επιλογή';

                return null;
            }
            $id = (string) $id;
            if (!isset($known[$id])) {
                $error = 'Η επιλογή δεν ανήκει στο προϊόν';

                return null;
            }
            if (isset($picked[$id])) {
                $error = 'Η επιλογή δόθηκε δύο φορές';

                return null;
            }
            $picked[$id] = $known[$id][1];
            $perGroup[$known[$id][0]] = ($perGroup[$known[$id][0]] ?? 0) + 1;
        }
        foreach ($groups as $g => $group) {
            $n = $perGroup[$g] ?? 0;
            if ($group['required'] && $n < 1) {
                $error = 'Απαιτείται επιλογή: ' . $group['title'];

                return null;
            }
            if ($n > $group['max']) {
                $error = 'Πάρα πολλές επιλογές: ' . $group['title'];

                return null;
            }
        }

        return array_map(static fn(array $c): array => ['name' => $c['name'], 'price' => $c['price']], array_values($picked));
    }

    /** Add to an entity's collection, which is a plain array on an object created in this request. */
    public static function append(object $owner, string $property, object $child): void
    {
        $get = 'get' . $property;
        $set = 'set' . $property;
        $collection = $owner->$get();
        if (is_array($collection)) {
            $collection[] = $child;
            $owner->$set($collection);
        } else {
            $collection->add($child);
        }
    }

    /**
     * Take a child out of an entity's collection in memory ONLY. The collections are `orphanRemoval`, so
     * `PersistentCollection::removeElement()` would schedule the row for deletion; a moved line must live on, and the
     * owning side (`order_id`) is what the database reads. Arrays (objects built in this request) are filtered.
     */
    public static function detach(object $owner, string $property, object $child): void
    {
        $get = 'get' . $property;
        $set = 'set' . $property;
        $collection = $owner->$get();
        if (is_array($collection)) {
            $owner->$set(array_values(array_filter($collection, static fn($c): bool => $c !== $child)));
        } elseif ($collection instanceof \Doctrine\ORM\PersistentCollection) {
            $collection->unwrap()->removeElement($child);
        } else {
            $collection->removeElement($child);
        }
    }
}
