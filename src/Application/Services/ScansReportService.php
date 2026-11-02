<?php

declare(strict_types=1);

namespace Application\Services;

final class ScansReportService
{
    /**
     * Compute all scan-derived metrics for a set of scans.
     *
     * @param iterable $scans  Scan entities for the period.
     * @return array{
     *   manHours: int,
     *   manMinutes: int,
     *   manSeconds: int,
     *   salaries: float,
     *   salariesPerRole: array<string, float>,
     * }
     */
    public function buildReport(iterable $scans): array
    {
        $totalMinutes    = 0;
        $salaries        = 0.0;
        $salariesPerRole = [];

        foreach ($scans as $scan) {
            // The entity owns the arithmetic (whole days included, an inverted row counted as zero); an open shift
            // has no span yet and contributes nothing.
            $minutes = $scan->getMinutes();

            if ($minutes === null) {
                continue;
            }

            $totalMinutes += $minutes;

            $salary    = $scan->getSalary();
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
