<?php

declare(strict_types=1);

namespace Tests\Functional;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two reservation migrations run with --dry-run. This is a plain TestCase on purpose, not a DatabaseTestCase:
 * the migrations take an ACCESS EXCLUSIVE lock on `reservations` (ALTER TABLE ... IF NOT EXISTS locks even when the
 * column is there), and DatabaseTestCase holds a transaction open that has already read the table, so the child
 * process would wait on the test forever. Here the test's own connection is in autocommit.
 */
final class ReservationMigrationsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function migrations(): array
    {
        return [
            'duration and requests' => ['add_reservation_duration_and_requests.php'],
            'status' => ['normalise_reservation_status.php'],
        ];
    }

    #[DataProvider('migrations')]
    public function test_dry_run_reports_counts_and_writes_nothing(string $file): void
    {
        $script = __DIR__ . '/../../migrations/' . $file;
        $this->assertFileExists($script);
        $db = $GLOBALS['test_container']->get(EntityManager::class)->getConnection();
        $this->assertFalse($db->isTransactionActive());
        $before = $db->fetchAllKeyValue('SELECT status, count(*) FROM reservations GROUP BY status');

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --dry-run 2>&1', $out, $code);
        $text = implode("\n", $out);

        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('Dry run: rolled back', $text);
        $this->assertMatchesRegularExpression('/\d+ of \d+ reservations|Rewrote \d+ rows/', $text);
        $this->assertSame($before, $db->fetchAllKeyValue('SELECT status, count(*) FROM reservations GROUP BY status'));
    }
}
