<?php

declare(strict_types=1);

namespace Domain\Services;

/**
 * The two numbers that govern how a print job is retried (spec 2026-10-29-printer-liveness 1.4). Both the queue query
 * and the Sdp action read them from here, so the query and the action cannot disagree about what "in flight" or "out of
 * attempts" means.
 */
final class PrintJobRetry
{
    /**
     * Hand-outs a job gets before it is failed. It counts hand-outs and nothing else: a `SetResponse success="false"`
     * does not move it, so five means five real tries.
     */
    public const MAX_ATTEMPTS = 5;

    /**
     * How long a job is withheld after it is handed out, in seconds. Handing a job out and the device's SetResponse are
     * two separate requests, so without this the next poll a few seconds later would match the same row and a device
     * whose response never arrives would print the same bill again on every poll. A duplicate bill is the worse failure;
     * a job holding the head of the queue for a minute is the lesser evil.
     */
    public const IN_FLIGHT_SECONDS = 60;
}
