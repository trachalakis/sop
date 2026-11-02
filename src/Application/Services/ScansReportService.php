<?php

declare(strict_types=1);

namespace Application\Services;

final class ScansReportService
{
    /**
     * Compute all scan-derived metrics for a set of scans.
     *
     * @param iterable $scans  Scan entities for the period.
     * @param \DateTimeInterface|null $now  the instant a check-out is compared against (a later one counts zero); defaults to Athens-now.
     * @return array{
     *   manHours: int,
     *   manMinutes: int,
     *   manSeconds: int,
     *   salaries: float,
     *   salariesPerRole: array<string, float>,
     * }
     */
    public function buildReport(iterable $scans, ?\DateTimeInterface $now = null): array
    {
        // One instant for the whole report, so two scans cannot disagree about what is "the future".
        $now             = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('Europe/Athens'));
        $totalMinutes    = 0;
        $salaries        = 0.0;
        $salariesPerRole = [];

        foreach ($scans as $scan) {
            // The entity owns the arithmetic (whole days included, an inverted row counted as zero); an open shift
            // has no span yet and contributes nothing.
            $minutes = $scan->getMinutes($now);

            if ($minutes === null) {
                continue;
            }

            $totalMinutes += $minutes;

            $salary    = $scan->getSalary($now);
            $salaries += $salary;

            if ($scan->getRoles() !== null) {
                foreach ($scan->getRoles() as $role) {
                    $salariesPerRole[$role] = ($salariesPerRole[$role] ?? 0.0) + $salary;
                }
            }
        }

        $manHours   = intdiv($totalMinutes, 60);
        $manMinutes = $totalMinutes % 60;

        return [
            'manHours'        => $manHours,
            'manMinutes'      => $manMinutes,
            'manSeconds'      => 0, // per-scan minutes drop seconds, so there are none to carry; the key stays for the screens
            'salaries'        => $salaries,
            'salariesPerRole' => $salariesPerRole,
        ];
    }
}
