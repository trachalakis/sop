<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Predict;

use Application\Http\JsonResponse;
use Closure;
use DateTimeImmutable;
use Domain\Repositories\ForecastExcludedDaysRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `DELETE /admin/api/predict/excluded/{day}`: count an excluded day as forecast history again. A day that is not
 * excluded answers 404. Answers {@see ListData::payload()} for the date on screen (`?date=`).
 */
final class IncludeDay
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
        $day = ListData::validDay(isset($args['day']) && is_string($args['day']) ? $args['day'] : null);
        $row = $day === null ? null : $this->days->findDay($day);
        if ($row === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η ημέρα δεν είναι εξαιρεμένη');
        }
        $this->days->remove($row);

        $now = $this->clock === null ? null : ($this->clock)();

        return JsonResponse::ok($response, $this->list->payload(ListData::queryDate($request->getQueryParams()), $now));
    }
}
