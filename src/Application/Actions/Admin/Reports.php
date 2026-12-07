<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Reports\ListReport;
use Application\Actions\Admin\Api\Reports\ReportScope;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Reports page: the API's own payload for the URL's question, and the menus the filter offers, embedded as Vue
 * props (`{data, menus}`; `data` already carries `filters`, so there is no second copy of them to disagree).
 *
 * The question is `ReportScope::ask()` (which is `ReportQuery::parse()` and `ReportScope::resolve()`), the same call
 * the endpoint and the CSV export make, and the payload is `ListReport::payload()`, so the first paint and every
 * later read serve one shape.
 *
 * What differs from the endpoint is what a refusal does. An endpoint answers 422 to a date it cannot read; a page is
 * reached by a bookmark and by hand-edited URLs, and opens on something instead (spec 1.4, and the Languages page
 * settled the same question the same way). So a key the endpoint would refuse -- `from`, `to`, `waiter` -- is dropped
 * and the question asked again; a custom range that loses a date is no longer a range, so it falls back to today.
 * `period`, `view` and `menu` are sanitised by the parser itself, which also reads an array where a string belongs
 * (`?period[]=x`) as no value at all. Nothing refused or malformed is ever handed to a query.
 *
 * "Now" comes from `ReportScope::now()`, which builds it in the explicit zone: nothing in this application sets
 * PHP's default timezone, and a bare `new DateTimeImmutable()` would shift every trading day on a host whose
 * php.ini differs. It is the one place the zone is chosen, for this page and `ListReport` alike.
 *
 * A period before the format cutoff is not an error: it renders, with `period.reportable` false, and the screen says
 * why instead of printing zeroes.
 */
final class Reports
{
    public function __construct(
        private Twig $twig,
        private ListReport $report,
        private Connection $connection
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        [$query, $raw] = $this->question($request->getQueryParams());

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'reports',
            'pageTitle' => 'Αναφορές',
            'activeNavLink' => 'reports',
            'props' => [
                'data' => $this->report->payload($query, $raw),
                'menus' => $this->menus(),
            ],
        ]);
    }

    /**
     * The resolved question and the raw query it was made from. Asked once as given; if the endpoint would have
     * refused it, asked again without the keys it refused. That second question cannot be refused: the only keys
     * that are ever refused are `from`, `to` and `waiter`, and a custom period that loses a date loses the period
     * with it (see `without()`), so what is left is a period that needs no range and no waiter at all.
     *
     * @param array<string, mixed> $raw
     * @return array{0: array, 1: array<string, mixed>}
     */
    private function question(array $raw): array
    {
        // One instant for both asks, so a refused question and its repair cannot straddle a trading-day boundary.
        $now = ReportScope::now();
        $query = ReportScope::ask($raw, $this->connection, $now);
        if ($query['errors'] === []) {
            return [$query, $raw];
        }

        $raw = self::without($raw, array_keys($query['errors']));

        return [ReportScope::ask($raw, $this->connection, $now), $raw];
    }

    /**
     * @param array<string, mixed> $raw
     * @param string[] $refused the keys the parser or the scope refused
     * @return array<string, mixed>
     */
    private static function without(array $raw, array $refused): array
    {
        foreach ($refused as $key) {
            unset($raw[$key]);
        }
        // A custom range that lost a date is not a range, and a custom period with no range is refused too.
        if (($raw['period'] ?? null) === 'custom' && array_intersect(['from', 'to'], $refused) !== []) {
            unset($raw['period'], $raw['from'], $raw['to']);
        }

        return $raw;
    }

    /**
     * Only the ACTIVE menus: the filter offers the menus a report can still be narrowed to. An inactive menu's
     * orders stay in the all-menus totals, and a hand-typed `?menu=<its id>` still filters by it (the id exists,
     * so {@see ReportScope} keeps it), but it is not listed as a choice. The id is an int, because the chip group
     * compares it with `===`.
     *
     * @return list<array{id: int, name: string}>
     */
    private function menus(): array
    {
        return array_map(
            static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $this->connection->fetchAllAssociative('SELECT id, name FROM menus WHERE is_active = true ORDER BY id')
        );
    }
}
