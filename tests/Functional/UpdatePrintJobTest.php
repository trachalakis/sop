<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Actions\Admin\UpdatePrintJob;
use Application\Actions\Sdp;
use Application\Services\LogThrottle;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use Domain\Repositories\PrintersRepository;
use Domain\Repositories\PrintJobsRepository;
use Domain\Services\PrintJobRetry;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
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
 * Putting a job back to pending from any other status goes through `PrintJob::requeue()`, which resets what the retry
 * ceiling rests on; a job that is already pending is left as it is. Before it did, a job re-pended with `attempts` still
 * at the ceiling was re-failed by the very next poll, and the button did nothing: the two `..._survives_the_next_poll`
 * tests are the assertions that would have caught it, because they look AFTER a poll rather than straight after the save.
 */
final class UpdatePrintJobTest extends DatabaseTestCase
{
    private function job(
        PrintJobStatus $status,
        ?DateTimeImmutable $failedAt = null,
        string $createdAt = 'now',
        string $printer = '',
    ): PrintJob {
        $job = new PrintJob();
        $job->setPrinter($printer !== '' ? $printer : 'label-' . bin2hex(random_bytes(4)));
        $job->setXml('<epos-print/>');
        $job->setStatus($status);
        $job->setCreatedAt(new DateTimeImmutable($createdAt, new DateTimeZone('Europe/Athens')));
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

    public function test_a_requeued_job_survives_the_next_poll(): void
    {
        // Out of attempts, handed out ten seconds ago, hand-set to failed: the shape a failure must survive being
        // re-pended from (a job failed by Sdp itself always has a last attempt at least a minute old, which the
        // completed case below covers). Created 47 hours ago on purpose: nextFor() refuses anything older than 48, so an
        // older fixture (the live queue's 37 are all months old) would be re-failed by strandedFor() whether or not
        // requeue() worked.
        $printer = 'label-' . bin2hex(random_bytes(4));
        $job = $this->job(PrintJobStatus::pending, null, '-47 hours', $printer);
        $job->setAttempts(PrintJobRetry::MAX_ATTEMPTS);
        $job->setLastAttemptedAt(new DateTimeImmutable('-10 seconds', new DateTimeZone('Europe/Athens')));
        $job->setError('device offline');
        $job->markFailed(new DateTimeImmutable('-5 seconds', new DateTimeZone('Europe/Athens')));
        $this->em->flush();

        $this->assertRepended($job, $printer, 'failed');
    }

    public function test_a_completed_job_re_pended_for_a_reprint_survives_the_next_poll(): void
    {
        // A job that printed on its fifth hand-out is `completed` with attempts at the ceiling. Re-pending it to reprint
        // must reset them too, or exhaustedFor() fails it on the next poll and the button does nothing: so the gate in
        // the action is "not already pending", not "was failed".
        $printer = 'label-' . bin2hex(random_bytes(4));
        $job = $this->job(PrintJobStatus::completed, null, '-1 hour', $printer);
        $job->setAttempts(PrintJobRetry::MAX_ATTEMPTS);
        $job->setLastAttemptedAt(new DateTimeImmutable('-3 hours', new DateTimeZone('Europe/Athens')));
        $this->em->flush();

        $this->assertRepended($job, $printer, 'completed');
    }

    /** Re-pend `$job` through the action, poll its printer, and assert the poll handed it out rather than failing it. */
    private function assertRepended(PrintJob $job, string $printer, string $was): void
    {
        $this->assertSame($was, $job->getStatus(), 'the fixture starts in the status the test names');
        $id = $job->getId();

        $this->save($job, 'pending');
        $handedOut = $this->poll($printer);
        $this->em->clear();
        $after = $this->em->find(PrintJob::class, $id);

        $this->assertSame('pending', $after->getStatus(), 'a poll must not fail it again');
        $this->assertNull($after->getError());
        $this->assertNull($after->getFailedAt());
        $this->assertStringContainsString('<printjobid>' . $id . '</printjobid>', (string) $handedOut->getBody(), 'and the poll hands it out');
        $this->assertSame(1, $after->getAttempts(), 'its first hand-out since the retry, not the ceiling plus one');
    }

    public function test_re_saving_a_pending_job_does_not_spend_back_its_attempts(): void
    {
        // Only a job that is NOT already pending is re-queued. Saving the form over a job that is in flight must not
        // zero `last_attempted_at`, or the next poll hands the same bill out again while it is still printing.
        $attempted = new DateTimeImmutable('-10 seconds', new DateTimeZone('Europe/Athens'));
        $job = $this->job(PrintJobStatus::pending);
        $job->setAttempts(3);
        $job->setLastAttemptedAt($attempted);
        $this->em->flush();

        $saved = $this->save($job, 'pending');

        $this->assertSame(3, $saved->getAttempts());
        $this->assertNotNull($saved->getLastAttemptedAt());
    }

    private function poll(string $printer): \Psr\Http\Message\ResponseInterface
    {
        $original = $_ENV['PRINTER_ENDPOINT_KEY'] ?? null;
        unset($_ENV['PRINTER_ENDPOINT_KEY']); // a developer's app/.env may carry a key, which would refuse the poll
        $directory = sys_get_temp_dir() . '/sop-throttle-test-' . bin2hex(random_bytes(6));
        try {
            $action = new Sdp(
                $this->container->get(PrintJobsRepository::class),
                $this->container->get(PrintersRepository::class),
                (new Logger('test'))->pushHandler(new NullHandler()),
                new LogThrottle($directory),
            );

            return $action(
                (new ServerRequestFactory())->createServerRequest('POST', '/printers/sdp')
                    ->withParsedBody(['ConnectionType' => 'GetRequest', 'ID' => $printer]),
                new Response(),
                [],
            );
        } finally {
            if ($original !== null) {
                $_ENV['PRINTER_ENDPOINT_KEY'] = $original;
            }
            @unlink($directory . '/printer-log-throttle.log');
            @rmdir($directory);
        }
    }
}
