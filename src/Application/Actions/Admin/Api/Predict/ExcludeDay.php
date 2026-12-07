<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Predict;

use Application\Http\JsonResponse;
use Application\Services\ReportPeriod;
use Closure;
use DateTimeImmutable;
use Domain\Entities\ForecastExcludedDay;
use Domain\Repositories\ForecastExcludedDaysRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/predict/excluded/{day}` `{note?}`: stop a trading day counting as forecast history (upsert; a
 * second PUT replaces the note). Only a day **before today** and on/after {@see ReportPeriod::FORMAT_CHANGED_AT} can
 * be excluded -- today, a future day, a pre-floor day or a non-date answer 422. Answers
 * {@see ListData::payload()} for the date on screen (`?date=`).
 */
final class ExcludeDay
{
    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        private ForecastExcludedDaysRepository $days,
        private ListData $list,
        private ?Closure $clock = null,
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $now = ListData::athensNow($this->clock === null ? null : ($this->clock)());
        $today = ReportPeriod::tradingDayOf($now)->format('Y-m-d');

        $day = ListData::validDay(isset($args['day']) && is_string($args['day']) ? $args['day'] : null);
        if ($day === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη ημερομηνία', ['day' => 'invalid']);
        }
        if ($day >= $today) {
            return JsonResponse::error($response, 422, 'validation', 'Μόνο μια περασμένη ημέρα μπορεί να εξαιρεθεί', ['day' => 'not_past']);
        }
        if ($day < ReportPeriod::FORMAT_CHANGED_AT) {
            return JsonResponse::error($response, 422, 'validation', 'Η ημέρα είναι πριν από το διαθέσιμο ιστορικό', ['day' => 'before_history']);
        }

        $body = $request->getParsedBody();
        $note = is_array($body) ? ($body['note'] ?? null) : null;
        if ($note !== null && !is_string($note)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη σημείωση', ['note' => 'invalid']);
        }
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note) > ForecastExcludedDay::NOTE_MAX) {
            return JsonResponse::error($response, 422, 'validation', 'Η σημείωση είναι πολύ μεγάλη', ['note' => 'too_long']);
        }
        $note = $note === '' ? null : $note;

        $row = $this->days->findDay($day);
        if ($row === null) {
            $row = new ForecastExcludedDay($day, $note, $now);
        } else {
            $row->setNote($note);
        }
        $this->days->save($row);

        return JsonResponse::ok($response, $this->list->payload(ListData::queryDate($request->getQueryParams()), $now));
    }
}
