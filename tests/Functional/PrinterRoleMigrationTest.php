<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;

/**
 * migrations/add_printer_role.php, run for real but never against `printers`.
 *
 * The migration is a standalone script that opens its own connection and commits, so it cannot run inside the
 * rolled-back transaction DatabaseTestCase gives a test, and `printers` is the owner's live data. So this test runs a
 * COPY of the script in a child process with every `printers` renamed to a TEMPORARY table that exists only for that
 * session, seeded with the three shapes the install has (receipt, utility-only, plain). Nothing outside the child's
 * own session can see it, and it is gone when the child exits.
 */
final class PrinterRoleMigrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/printer-role-migration-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** @return array{first: string, second: string, afterFirst: array<string, array<string, mixed>>, rows: array<string, array<string, mixed>>} `afterFirst` is the table after the first run, `rows` after the second */
    private function migrate(): array
    {
        $root = dirname(__DIR__, 2);
        $source = file_get_contents($root . '/migrations/add_printer_role.php');
        $this->assertNotFalse($source);

        $table = 'zz_printers_scratch';
        $copy = preg_replace('/\bprinters\b/', $table, $source, -1, $renamed);
        $this->assertGreaterThan(0, $renamed);
        $copy = str_replace("require __DIR__ . '/lib/migration_bootstrap.php'", "require __DIR__ . '/stub_bootstrap.php'", $copy, $stubbed);
        $this->assertSame(1, $stubbed, 'the copy reads its connection from the stub');
        file_put_contents($this->dir . '/migration.php', $copy);
        file_put_contents($this->dir . '/stub_bootstrap.php', "<?php\nreturn [\$GLOBALS['pdo'], false];\n");

        file_put_contents($this->dir . '/harness.php', <<<'PHP'
<?php
[$pdo] = require $argv[1] . '/lib/migration_bootstrap.php';
$GLOBALS['pdo'] = $pdo;
$pdo->exec("CREATE TEMPORARY TABLE zz_printers_scratch (name varchar PRIMARY KEY, is_receipt_printer boolean NOT NULL, is_utility_printer boolean NOT NULL)");
$pdo->exec("INSERT INTO zz_printers_scratch VALUES ('receipts', true, false), ('pass', false, true), ('plain', false, false)");

$run = function () use ($argv): string {
    ob_start();
    include $argv[2] . '/migration.php';
    return ob_get_clean();
};

$snapshot = fn () => $pdo->query('SELECT name, role, is_receipt_printer, is_utility_printer FROM zz_printers_scratch ORDER BY name')
    ->fetchAll(PDO::FETCH_ASSOC);

$first = $run();
$afterFirst = $snapshot();
// The owner relabels a printer between runs; a second run must not reset it.
$pdo->exec("UPDATE zz_printers_scratch SET role = 'bar' WHERE name IN ('plain', 'receipts')");
$second = $run();

echo json_encode(['first' => $first, 'second' => $second, 'afterFirst' => $afterFirst, 'rows' => $snapshot()]);
PHP);

        $command = sprintf(
            '%s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->dir . '/harness.php'),
            escapeshellarg($root . '/migrations'),
            escapeshellarg($this->dir)
        );
        exec($command, $lines, $status);
        $output = implode("\n", $lines);
        $this->assertSame(0, $status, $output);

        // The bootstrap prints a line of its own before the JSON.
        $json = substr($output, (int) strpos($output, '{'));
        $result = json_decode($json, true);
        $this->assertIsArray($result, $output);

        $result['rows'] = array_column($result['rows'], null, 'name');
        $result['afterFirst'] = array_column($result['afterFirst'], null, 'name');

        return $result;
    }

    public function test_it_maps_receipt_printers_to_bill_and_everything_else_to_kitchen(): void
    {
        $result = $this->migrate();

        $this->assertSame('bill', $result['afterFirst']['receipts']['role']);
        $this->assertSame('kitchen', $result['afterFirst']['pass']['role'], 'a utility printer is kitchen, not bill');
        $this->assertSame('kitchen', $result['afterFirst']['plain']['role']);
        $this->assertMatchesRegularExpression('/mapped to bill: 1\./', $result['first']);
    }

    public function test_it_writes_neither_legacy_boolean(): void
    {
        $result = $this->migrate();

        // After the first run AND after the second, which the owner has relabelled in between.
        foreach (['afterFirst', 'rows'] as $when) {
            $this->assertEquals(['receipts' => [true, false], 'pass' => [false, true], 'plain' => [false, false]], array_map(
                static fn (array $r) => [(bool) $r['is_receipt_printer'], (bool) $r['is_utility_printer']],
                $result[$when]
            ), $when);
        }
    }

    public function test_a_second_run_adds_nothing_and_resets_no_role(): void
    {
        $result = $this->migrate();

        $this->assertStringContainsString('is already there, so this run adds nothing', $result['second']);
        foreach (['plain', 'receipts'] as $name) {
            $this->assertSame('bar', $result['rows'][$name]['role'], "the second run left the owner-set role of $name alone");
        }
    }
}
