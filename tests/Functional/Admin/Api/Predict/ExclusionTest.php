<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Predict;

use Application\Actions\Admin\Api\Predict\ExcludeDay;
use Application\Actions\Admin\Api\Predict\IncludeDay;
use DateTimeImmutable;
use Domain\Entities\ForecastExcludedDay;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;
use Tests\Support\ForecastSeed;

/**
 * `PUT` / `DELETE /admin/api/predict/excluded/{day}` (spec `2026-12-07-forecast-page-design`, "Exclude a day"). The
 * clock is pinned to Thu 2033-06-16 12:00 Athens, so "today" is 2033-06-16; the history is three Wednesdays.
 */
final class ExclusionTest extends DatabaseTestCase
{
    private const NOW = '2033-06-16 12:00';

    protected function setUp(): void
    {
        parent::setUp();
        $seed = new ForecastSeed($this->em);
        $seed->clearExcluded();
        $gyros = $seed->item($seed->section('Grill'), 'Gyros');
        $seed->orders(10, '2033-05-25 20:00', true, 2, [[$gyros, 1, 5.0]]);
        $seed->orders(10, '2033-06-01 20:00', true, 3, [[$gyros, 1, 5.0]]);
        $seed->orders(12, '2033-06-08 20:00', true, 3, [[$gyros, 1, 5.0]]);
    }

    /** @return array{0:int, 1:array} */
    private function send(string $class, string $method, string $day, mixed $body = null, string $date = '2033-06-15'): array
    {
        $this->em->clear();
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/admin/api/predict/excluded/' . $day)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withQueryParams(['date' => $date]);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $action = $this->container->make($class, ['clock' => fn(): DateTimeImmutable => ForecastSeed::at(self::NOW)]);
        $response = $action($request, new Response(), ['day' => $day]);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function rows(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT day, note FROM forecast_excluded_days ORDER BY day');
    }

    public function test_exclude_upserts_and_answers_the_payload_for_the_date_on_screen(): void
    {
        [$status, $body] = $this->send(ExcludeDay::class, 'PUT', '2033-06-08', ['note' => '  Γάμος  ']);
        $this->assertSame(200, $status);
        $this->assertSame('2033-06-15', $body['date']);
        $this->assertSame([['day' => '2033-06-08', 'label' => 'Τετ 8 Ιουν 2033', 'note' => 'Γάμος']], $body['excluded']);
        $this->assertSame([['day' => '2033-06-08', 'note' => 'Γάμος']], $this->rows());

        // The second PUT replaces the note; still one row. A blank note is no note.
        [$status, $body] = $this->send(ExcludeDay::class, 'PUT', '2033-06-08', ['note' => '   ']);
        $this->assertSame(200, $status);
        $this->assertSame([['day' => '2033-06-08', 'note' => null]], $this->rows());

        // No body at all is fine too.
        [$status] = $this->send(ExcludeDay::class, 'PUT', '2033-06-01');
        $this->assertSame(200, $status);
        $this->assertCount(2, $this->rows());
        $row = $this->em->getRepository(ForecastExcludedDay::class)->find('2033-06-01');
        $this->assertSame(ForecastSeed::at(self::NOW)->getTimestamp(), $row->getCreatedAt()->getTimestamp());
    }

    public function test_exclusion_changes_the_next_forecast_and_including_restores_it(): void
    {
        [$status, $excluded] = $this->send(ExcludeDay::class, 'PUT', '2033-06-08', ['note' => 'Γιορτή']);
        $this->assertSame(200, $status);
        $this->assertSame(['2033-06-01', '2033-05-25'], array_column($excluded['day']['basedOn'], 'day'));

        [$status, $included] = $this->send(IncludeDay::class, 'DELETE', '2033-06-08');
        $this->assertSame(200, $status);
        $this->assertSame([], $included['excluded']);
        $this->assertSame(['2033-06-08', '2033-06-01', '2033-05-25'], array_column($included['day']['basedOn'], 'day'));
        $this->assertNotEquals($excluded['day']['forecast']['covers'], $included['day']['forecast']['covers']);
        $this->assertSame([], $this->rows());
    }

    public function test_only_a_past_day_can_be_excluded(): void
    {
        $cases = [
            '2033-06-16' => 'not_past',        // today
            '2033-06-20' => 'not_past',        // the future
            '2033-02-30' => 'invalid',
        ];
        foreach ($cases as $day => $reason) {
            [$status, $body] = $this->send(ExcludeDay::class, 'PUT', $day);
            $this->assertSame(422, $status, $day);
            $this->assertSame('validation', $body['error']['code'], $day);
            $this->assertSame(['day' => $reason], $body['error']['fields'], $day);
        }

        [$status, $body] = $this->send(ExcludeDay::class, 'PUT', '2033-06-08', ['note' => ['x']]);
        $this->assertSame(422, $status);
        $this->assertSame(['note' => 'invalid'], $body['error']['fields']);
        [$status, $body] = $this->send(ExcludeDay::class, 'PUT', '2033-06-08', ['note' => str_repeat('α', 256)]);
        $this->assertSame(422, $status);
        $this->assertSame(['note' => 'too_long'], $body['error']['fields']);

        // There is no history floor (removed 2026-12-09): any past day, however old, can be excluded.
        foreach (['2019-06-01', '2023-12-31', '2024-01-01'] as $day) {
            [$status] = $this->send(ExcludeDay::class, 'PUT', $day);
            $this->assertSame(200, $status, $day);
        }
        $this->assertSame(
            [['day' => '2019-06-01', 'note' => null], ['day' => '2023-12-31', 'note' => null], ['day' => '2024-01-01', 'note' => null]],
            $this->rows()
        );
    }

    public function test_including_a_day_that_is_not_excluded_is_404(): void
    {
        [$status, $body] = $this->send(IncludeDay::class, 'DELETE', '2033-06-08');
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $body['error']['code']);

        [$status] = $this->send(IncludeDay::class, 'DELETE', '2033-02-30');
        $this->assertSame(404, $status);
    }
}
