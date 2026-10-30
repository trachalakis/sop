<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\UpdatePrintJob;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\PrintJobsRepository;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;

/**
 * `/admin/print-jobs/update` is the third writer of `failed`, and the only one whose status is computed at run time
 * (`PrintJobStatus::from($input)`), so the source-reading tripwire in PrintJobFailureStampTest cannot see it. A
 * hand-set failure with no `failed_at` would be invisible on `/admin/print-jobs` the moment it was saved, which is
 * exactly the bug the column exists to fix, so it is covered here instead.
 *
 * What this file does NOT claim to fix: re-pending a job does not reset `attempts` or `last_attempted_at`, so a
 * device-failed job put back to pending is re-failed on the next poll. That is recorded as a precondition for the
 * Printers page sub-project, and it is why the deploy notes say to set PRINTER_ENDPOINT_KEY sooner rather than later.
 */
final class UpdatePrintJobTest extends DatabaseTestCase
{
    private function job(PrintJobStatus $status, ?DateTimeImmutable $failedAt = null): PrintJob
    {
        $job = new PrintJob();
        $job->setPrinter('label-' . bin2hex(random_bytes(4)));
        $job->setXml('<epos-print/>');
        $job->setStatus($status);
        $job->setCreatedAt(new DateTimeImmutable('now', new DateTimeZone('Europe/Athens')));
        if ($failedAt !== null) {
            $job->markFailed($failedAt);
        }
        $this->em->persist($job);
        $this->em->flush();

        return $job;
    }

    private function save(PrintJob $job, string $status): PrintJob
    {
        $action = new UpdatePrintJob(
            $this->container->get(PrintersRepository::class),
            $this->container->get(PrintJobsRepository::class),
            $this->container->get(Twig::class),
        );

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/print-jobs/update')
            ->withQueryParams(['id' => (string) $job->getId()])
            ->withParsedBody(['status' => $status, 'printer' => $job->getPrinter()]);

        $response = $action($request, new Response());
        $this->assertSame(302, $response->getStatusCode());

        $id = $job->getId();
        $this->em->clear();

        return $this->em->find(PrintJob::class, $id);
    }

    public function test_failing_a_job_by_hand_stamps_when_it_failed(): void
    {
        $job = $this->save($this->job(PrintJobStatus::pending), 'failed');

        $this->assertSame('failed', $job->getStatus());
        $this->assertNotNull($job->getFailedAt(), 'or the row would not appear on /admin/print-jobs at all');
    }

    public function test_re_saving_a_job_that_is_already_failed_keeps_the_original_time(): void
    {
        $failedAt = new DateTimeImmutable('2026-10-20 11:00:00+03:00');
        $job = $this->save($this->job(PrintJobStatus::failed, $failedAt), 'failed');

        // The job failed once. Re-saving the form is not a second failure, and moving the stamp would hold the row on
        // the page for another week each time the form was opened.
        $this->assertEquals($failedAt, $job->getFailedAt());
    }

    public function test_the_other_statuses_are_set_as_before(): void
    {
        foreach (['pending', 'completed'] as $status) {
            $job = $this->save($this->job(PrintJobStatus::failed, new DateTimeImmutable('-1 hour')), $status);

            $this->assertSame($status, $job->getStatus());
        }
    }
}
