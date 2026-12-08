<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Application\Services\Orders\OrderMoney;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Domain\Entities\OrderPayment;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /orders-app/api/orders/{id}/payments` `{amount, method, family?, share?: {index, count}, tendered?, expectedDue}`
 * (spec "Payments", "Even split"). All amounts are integer cents; a string or float is a 422.
 *
 * Every figure, the split included, is read from {@see OrderMoney} under the order lock; nothing here re-derives
 * family dues or split state. A share while a split is active must match it (else 409 `changed`); a share while none
 * is active starts a new one on the current due.
 */
final class TakePayment
{
    public const METHODS = ['cash', 'card', 'other'];

    public function __construct(private OrderWriter $writer, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = LineSupport::body($request);
        if ($body === null) {
            return LineSupport::badBody($response);
        }

        $errors = [];
        $amount = $body['amount'] ?? null;
        if (!is_int($amount)) {
            $errors['amount'] = 'Το ποσό πρέπει να είναι ακέραιος αριθμός λεπτών';
        }
        $method = $body['method'] ?? null;
        if (!is_string($method) || !in_array($method, self::METHODS, true)) {
            $errors['method'] = 'Μη έγκυρος τρόπος πληρωμής';
        }
        $expectedDue = $body['expectedDue'] ?? null;
        if (!is_int($expectedDue)) {
            $errors['expectedDue'] = 'Απαιτείται το τρέχον υπόλοιπο σε λεπτά';
        }

        $family = $body['family'] ?? null;
        $share = $body['share'] ?? null;
        if ($family !== null && $share !== null) {
            $errors['family'] = 'Η οικογένεια και η μερίδα δεν επιτρέπονται μαζί';
        } elseif ($family !== null && (!is_int($family) || $family < 1 || $family > 99)) {
            $errors['family'] = 'Η οικογένεια πρέπει να είναι από 1 έως 99';
        }
        $index = $count = null;
        if ($share !== null) {
            $index = is_array($share) ? ($share['index'] ?? null) : null;
            $count = is_array($share) ? ($share['count'] ?? null) : null;
            if (!is_int($count) || $count < 2 || $count > 8) {
                $errors['share'] = 'Οι μερίδες πρέπει να είναι από 2 έως 8';
            } elseif (!is_int($index) || $index < 1 || $index > $count) {
                $errors['share'] = 'Μη έγκυρη μερίδα';
            }
        }

        $tendered = $body['tendered'] ?? null;
        if ($tendered !== null) {
            if ($method !== 'cash') {
                $errors['tendered'] = 'Η είσπραξη επιτρέπεται μόνο για μετρητά';
            } elseif (!is_int($tendered) || (is_int($amount) && $tendered < $amount)) {
                $errors['tendered'] = 'Το ποσό που δόθηκε πρέπει να είναι ακέραιο και τουλάχιστον όσο η πληρωμή';
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη πληρωμή', $errors);
        }

        $paymentId = null;
        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order, $now, $user) use (
            $amount, $method, $expectedDue, $family, $index, $count, $tendered, &$paymentId
        ): array {
            $money = OrderMoney::of($order);
            if ($money['due'] !== $expectedDue) {
                return ['refusal' => [409, 'changed', 'Ο λογαριασμός άλλαξε, δείτε τον ξανά']];
            }

            $shareBase = null;
            if ($count !== null) {
                $split = $money['split'];
                if ($split !== null) {
                    if ($split['count'] !== $count || in_array($index, $split['paidIndexes'], true)) {
                        return ['refusal' => [409, 'changed', 'Η μοιρασιά άλλαξε, δείτε την ξανά']];
                    }
                    $base = $split['base'];
                    $shares = $split['shares'];
                } else {
                    $base = $money['due'];
                    if ($base <= 0) {
                        return self::amountRefusal('Δεν υπάρχει υπόλοιπο για μοιρασιά', 0);
                    }
                    $shares = OrderMoney::shares($base, $count);
                }
                if ($amount !== $shares[$index - 1]) {
                    return self::amountRefusal('Η μερίδα πρέπει να είναι ακριβώς ' . self::euro($shares[$index - 1]), $shares[$index - 1]);
                }
                $shareBase = $base;
            } else {
                if ($family !== null) {
                    if (!isset($money['families'][$family])) {
                        return ['refusal' => [422, 'validation', 'Άγνωστη οικογένεια', ['family' => 'Η οικογένεια δεν έχει γραμμές']]];
                    }
                    $max = $money['families'][$family]['due'];
                } else {
                    $max = $money['due'];
                }
                if ($amount <= 0 || $amount > $max) {
                    return self::amountRefusal('Το ποσό πρέπει να είναι από 0,01 έως ' . self::euro(max(0, $max)), $max);
                }
            }

            $payment = new OrderPayment();
            $payment->setOrder($order);
            $payment->setAmountCents($amount);
            $payment->setMethod($method);
            $payment->setFamily($family);
            $payment->setShareIndex($index);
            $payment->setShareCount($count);
            $payment->setShareBaseCents($shareBase);
            $payment->setTenderedCents($tendered);
            $payment->setUser($user);
            $payment->setCreatedAt($now);
            $order->addPayment($payment);
            $this->em->persist($payment);
            $this->em->flush();   // the answer names the payment's id
            $paymentId = $payment->getId();

            return [];
        });

        if (!isset($result['refusal'])) {
            $result['paymentId'] = $paymentId;
            $result['change'] = $tendered === null ? null : $tendered - $amount;
        }

        return $this->writer->respond($response, $result, 201);
    }

    /** @return array{refusal: array} */
    private static function amountRefusal(string $message, int $max): array
    {
        return ['refusal' => [422, 'validation', 'Μη έγκυρο ποσό', ['amount' => $message, 'max' => (string) max(0, $max)]]];
    }

    private static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }
}
