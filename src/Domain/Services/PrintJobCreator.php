<?php

declare(strict_types=1);

namespace Domain\Services;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\PrintJob;
use Domain\Entities\User;
use Domain\Enums\PrintJobStatus;

/**
 * The one way a print job is created (spec 2026-11-02-print-queue-page 1.3, 1.7). Three paths make jobs --
 * `POST /print-jobs/create`, the Printers page's test print and the GraphQL `createPrintJob` mutation -- and each of
 * them would otherwise have to remember to stamp the creator, clean the title and prune; one of them forgetting is a
 * retention regime that silently does not apply on that path.
 *
 * **`created_by` is the session user, read here and never from a request body.** The name is the person's full name,
 * cut to the column's 64 characters; with nobody signed in (or something other than a User in the session) it stays
 * NULL rather than being invented. It is read at create time, per job, from `$_SESSION['user']` (app/dependencies.php wires
 * a closure over it, deliberately NOT the cached 'SessionUser' entry): on `/api/graph-ql` that entry is resolved while the
 * routes are registered, before `TokenAuthentication` fills `$_SESSION['user']`, and would stay NULL for the request.
 *
 * **The title is data from a client, so it is never a reason to refuse a job.** A non-string is ignored; invalid UTF-8
 * is scrubbed and NUL bytes dropped (PostgreSQL refuses both in a varchar, which would turn a bad label into a 500
 * and lose a bill); it is cut to the column's 255 characters; and a blank one is NULL, so the page's fallback line
 * applies. A stale client or the iOS app, which send none, create exactly the job they always did.
 *
 * **The prune rides in the creation's transaction**, so a rolled-back creation prunes nothing. It is deliberately here
 * and not in the SDP/status endpoints, which are the unauthenticated device hot path.
 */
final class PrintJobCreator
{
    public const TITLE_LENGTH = 255;
    public const CREATED_BY_LENGTH = 64;

    /** @var Closure(): mixed */
    private Closure $sessionUser;

    /**
     * @param (callable(): mixed)|null $sessionUser the signed-in user (app/dependencies.php passes a closure over
     *        `$_SESSION['user']`); without one nobody is recorded as the creator.
     */
    public function __construct(
        private EntityManager $em,
        private PrintJobRetention $retention,
        ?callable $sessionUser = null
    ) {
        $this->sessionUser = $sessionUser === null ? fn() => null : Closure::fromCallable($sessionUser);
    }

    /** Create a pending job for the printer NAME, stamp its creator, prune finished jobs, and commit together. */
    public function create(string $printer, string $xml, mixed $title, DateTimeImmutable $now): PrintJob
    {
        $job = new PrintJob();
        $job->setPrinter($printer);
        $job->setXml($xml);
        $job->setStatus(PrintJobStatus::pending);
        $job->setCreatedAt($now);
        $job->setTitle(self::cleanTitle($title));
        $job->setCreatedBy($this->creator());

        $this->em->wrapInTransaction(function () use ($job, $now): void {
            $this->em->persist($job);
            $this->em->flush();
            $this->retention->prune($now);
        });

        return $job;
    }

    /** What a client's `title` becomes: a string of at most 255 characters, or NULL. */
    public static function cleanTitle(mixed $title): ?string
    {
        if (!is_string($title)) {
            return null;
        }
        $title = trim(str_replace("\0", '', mb_scrub($title, 'UTF-8')));

        return $title === '' ? null : mb_substr($title, 0, self::TITLE_LENGTH, 'UTF-8');
    }

    private function creator(): ?string
    {
        $user = ($this->sessionUser)();
        if (!$user instanceof User) {
            return null;
        }
        $name = trim($user->getFullName());

        return $name === '' ? null : mb_substr($name, 0, self::CREATED_BY_LENGTH, 'UTF-8');
    }
}
