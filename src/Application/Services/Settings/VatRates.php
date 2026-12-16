<?php

declare(strict_types=1);

namespace Application\Services\Settings;

use Doctrine\ORM\EntityManager;
use Domain\Entities\VatRate;
use Domain\Repositories\VatRatesRepository;

/**
 * The one door to the restaurant's VAT rates, for readers and writers alike. Unlike the other settings they are
 * rows of their own (`vat_rates`), not a JSON section, because a menu item points at one by id.
 *
 * The Settings page edits them as ONE list and saves the whole list: {@see self::replace()} updates the rows that
 * carry an `id`, adds the ones that do not, and removes the stored ones the list leaves out. Nothing is written
 * unless every row is valid and no removed rate is still named by a menu item.
 */
final class VatRates
{
    public const MAX_ROWS = 30;
    public const NAME_LENGTH = 64;

    public function __construct(private VatRatesRepository $rates, private EntityManager $em)
    {
    }

    /** @return list<array{id: int, name: string, rate: float}> in the owner's order */
    public function all(): array
    {
        return array_map(
            static fn(VatRate $r): array => ['id' => $r->getId(), 'name' => $r->getName(), 'rate' => $r->getRate()],
            $this->rates->ordered()
        );
    }

    /**
     * Replace the whole list.
     *
     * @param mixed $input the list a client sent: rows of `{id?, name, rate}`
     * @return array{errors: array<string, string>, conflict: ?string} `errors` are machine keys by `"<row>.<field>"`
     *         (or `"list"`): required | invalid | too_long | too_small | too_large | too_many | duplicate;
     *         `conflict` is a Greek sentence naming a removed rate that menu items still use. Both empty = saved.
     */
    public function replace(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            return ['errors' => ['list' => 'invalid'], 'conflict' => null];
        }
        if (count($input) > self::MAX_ROWS) {
            return ['errors' => ['list' => 'too_many'], 'conflict' => null];
        }

        /** @var array<int, VatRate> $stored */
        $stored = [];
        foreach ($this->rates->ordered() as $rate) {
            $stored[$rate->getId()] = $rate;
        }

        $errors = [];
        $rows = [];
        $seenNames = [];
        $seenIds = [];
        foreach ($input as $i => $row) {
            if (!is_array($row)) {
                $errors["$i.name"] = 'invalid';
                continue;
            }

            $id = null;
            if (array_key_exists('id', $row) && $row['id'] !== null) {
                $id = is_int($row['id']) || (is_string($row['id']) && ctype_digit($row['id'])) ? (int) $row['id'] : 0;
                if (!isset($stored[$id]) || isset($seenIds[$id])) {
                    $errors["$i.name"] = 'invalid';
                    continue;
                }
                $seenIds[$id] = true;
            }

            $name = is_string($row['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '') : null;
            if ($name === null || $name === '') {
                $errors["$i.name"] = $name === null && array_key_exists('name', $row) && $row['name'] !== null ? 'invalid' : 'required';
            } elseif (mb_strlen($name) > self::NAME_LENGTH) {
                $errors["$i.name"] = 'too_long';
            } else {
                $key = mb_strtolower($name);
                if (isset($seenNames[$key])) {
                    $errors["$i.name"] = 'duplicate';
                }
                $seenNames[$key] = true;
            }

            $rate = self::rateOf($row['rate'] ?? null);
            if (is_string($rate)) {
                $errors["$i.rate"] = $rate;
            }

            $rows[] = ['id' => $id, 'name' => $name, 'rate' => $rate];
        }
        if ($errors !== []) {
            return ['errors' => $errors, 'conflict' => null];
        }

        $removed = array_diff_key($stored, $seenIds);
        if ($removed !== []) {
            $counts = $this->rates->itemCounts();
            foreach ($removed as $rate) {
                $n = $counts[$rate->getId()] ?? 0;
                if ($n > 0) {
                    return ['errors' => [], 'conflict' => sprintf(
                        'Ο συντελεστής «%s» χρησιμοποιείται από %s — αλλάξτε τον συντελεστή τους πρώτα',
                        $rate->getName(),
                        $n === 1 ? '1 προϊόν' : $n . ' προϊόντα'
                    )];
                }
            }
        }

        $this->em->wrapInTransaction(function () use ($rows, $stored, $removed): void {
            foreach ($removed as $rate) {
                $this->em->remove($rate);
            }
            foreach ($rows as $position => $row) {
                if ($row['id'] === null) {
                    $this->em->persist(new VatRate($row['name'], $row['rate'], $position));
                    continue;
                }
                $rate = $stored[$row['id']];
                $rate->setName($row['name']);
                $rate->setRate($row['rate']);
                $rate->setPosition($position);
            }
        });

        return ['errors' => [], 'conflict' => null];
    }

    /** The percentage as a float with at most two decimals, or the refusal's machine key. */
    private static function rateOf(mixed $value): float|string
    {
        if ($value === null || $value === '') {
            return 'required';
        }
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            return 'invalid';
        }
        $rate = (float) $value;
        if (!is_finite($rate) || abs($rate * 100 - round($rate * 100)) > 1e-6) {
            return 'invalid';
        }
        if ($rate < 0) {
            return 'too_small';
        }
        if ($rate > 100) {
            return 'too_large';
        }

        return round($rate, 2);
    }
}
