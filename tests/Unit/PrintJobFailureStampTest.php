<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use Domain\Entities\PrintJob;
use Domain\Enums\PrintJobStatus;
use PHPUnit\Framework\TestCase;

/**
 * `failed_at` is only worth having if it is set every time a job becomes `failed`. Three places can fail a job — the
 * retry ceiling, the stranded-on-contact sweep and the admin form — and a fourth will be added by the Printers page,
 * so the transition is named on the entity (`markFailed`) and this file pins that nothing in production performs it
 * any other way. A row failed with `failed_at` NULL would vanish from `/admin/print-jobs` at the moment it stopped
 * being recoverable, which is the bug the column exists to fix.
 */
final class PrintJobFailureStampTest extends TestCase
{
    public function test_mark_failed_sets_the_status_and_the_time_together(): void
    {
        $at = new DateTimeImmutable('2026-10-30 09:15:00+02:00');
        $job = new PrintJob();
        $job->setStatus(PrintJobStatus::pending);

        $this->assertNull($job->getFailedAt());

        $job->markFailed($at);

        $this->assertSame('failed', $job->getStatus());
        $this->assertSame($at, $job->getFailedAt());
    }

    public function test_the_clock_is_the_callers_so_a_failure_can_be_stamped_at_a_chosen_time(): void
    {
        // The rest of this programme keeps "now" out of the entities and builds it in Europe/Athens at the edge, and
        // every test below needs to fail a job at an instant it chooses rather than at the instant it runs.
        $job = new PrintJob();
        $job->setStatus(PrintJobStatus::pending);
        $job->markFailed(new DateTimeImmutable('2026-01-01 00:00:00+02:00'));

        $this->assertSame('2026-01-01 00:00:00', $job->getFailedAt()->format('Y-m-d H:i:s'));
    }

    /**
     * The tripwire. `setStatus(PrintJobStatus::failed)` sets a status and no time, so production code must not call
     * it: it is `markFailed()` or nothing. This reads the source because there is no language-level way to forbid it —
     * `setStatus` is still needed for `pending` and `completed`, and the tests themselves use it to build the one row
     * this rule allows to exist, a `failed` row with no stamp (the 37 the first migration stranded).
     *
     * Its limit, stated so nobody trusts it further than it goes: it catches the literal, not a status computed at run
     * time. The one place that built a status from input, the legacy `UpdatePrintJob`, was deleted with the print queue
     * page; the queue's own writes name their status (`markFailed()`, `cancel()`, `requeue()`).
     */
    public function test_nothing_in_production_fails_a_job_without_stamping_it(): void
    {
        $offenders = [];
        $source = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src'));
        foreach ($source as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $matches = preg_match_all(
                '/setStatus\(\s*\\\\?(?:Domain\\\\Enums\\\\)?PrintJobStatus::failed/',
                (string) file_get_contents($file->getPathname()),
                $found,
            );
            if ($matches > 0) {
                $offenders[$file->getPathname()] = $matches;
            }
        }

        $this->assertSame([], $offenders, 'use PrintJob::markFailed($now), which sets failed_at too');
    }

    /** The regex above would be worthless if it could not see the call it is looking for. */
    public function test_the_tripwire_can_see_such_a_call(): void
    {
        $samples = [
            '$job->setStatus(PrintJobStatus::failed);',
            '$job->setStatus( PrintJobStatus::failed );',
            '$job->setStatus(\Domain\Enums\PrintJobStatus::failed);',
            '$printJob->setStatus(Domain\Enums\PrintJobStatus::failed);',
        ];
        foreach ($samples as $sample) {
            $this->assertSame(
                1,
                preg_match_all('/setStatus\(\s*\\\\?(?:Domain\\\\Enums\\\\)?PrintJobStatus::failed/', $sample),
                $sample,
            );
        }

        $this->assertSame(0, preg_match_all(
            '/setStatus\(\s*\\\\?(?:Domain\\\\Enums\\\\)?PrintJobStatus::failed/',
            '$job->setStatus(PrintJobStatus::completed);',
        ));
    }
}
