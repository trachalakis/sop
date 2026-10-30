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
 * session, seeded with every (receipt, utility) pair the booleans can hold. Nothing outside the child's own session
 * can see it, and it is gone when the child exits.
 *
 * The child connects with the app's live credentials and the script commits, so a `printers` the rename missed would
 * write to the owner's rows before any assertion ran. The copy is therefore checked BEFORE the child is spawned: with
 * comments stripped and the scratch name removed, no `printers` may remain in any case.
 */
final class PrinterRoleMigrationTest extends TestCase
{
    private const TABLE = 'zz_printers_scratch';

    /** The four pairs, so no population coincides with another: a receipt printer that is also a utility printer is the row that shows a write to either boolean. */
    private const SEEDED = [
        'both' => [true, true],
        'pass' => [false, true],
        'plain' => [false, false],
        'receipts' => [true, false],
    ];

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

    /** The script's source with its comments removed, so a word in prose cannot be mistaken for a table name. */
    private function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    /**
     * Runs the copy and returns what the child reported.
     *
     * @return array{
     *     first: string,
     *     second: ?string,
     *     afterFirst: array<string, array<string, mixed>>,
     *     rows: array<string, array<string, mixed>>,
     *     columns: list<string>,
     *     column: array<string, mixed>|null
     * } `afterFirst` is the table after the first run, `rows` after the second (the same when there is no second run),
     *   `columns` the table's column names after the first run, `column` the `role` column's catalogue entry then.
     */
    private function migrate(bool $dryRun): array
    {
        $root = dirname(__DIR__, 2);
        $source = file_get_contents($root . '/migrations/add_printer_role.php');
        $this->assertNotFalse($source);

        $copy = $this->withoutComments($source);
        $copy = preg_replace('/\bprinters\b/i', self::TABLE, $copy, -1, $renamed);
        $this->assertGreaterThan(0, $renamed);
        // The safety property, asserted before anything runs: nothing in the copy still names the live table.
        $this->assertSame(
            0,
            preg_match('/printers/i', str_replace(self::TABLE, '', $copy)),
            'the rewritten migration must not mention the live printers table anywhere'
        );
        $copy = str_replace("require __DIR__ . '/lib/migration_bootstrap.php'", "require __DIR__ . '/stub_bootstrap.php'", $copy, $stubbed);
        $this->assertSame(1, $stubbed, 'the copy reads its connection from the stub');
        file_put_contents($this->dir . '/migration.php', $copy);
        // The stub takes --dry-run from the child's own argv, exactly as the real bootstrap does.
        file_put_contents(
            $this->dir . '/stub_bootstrap.php',
            "<?php\nreturn [\$GLOBALS['pdo'], in_array('--dry-run', \$GLOBALS['argv'], true)];\n"
        );

        file_put_contents($this->dir . '/harness.php', <<<'PHP'
<?php
[$pdo] = require $argv[1] . '/lib/migration_bootstrap.php';
$GLOBALS['pdo'] = $pdo;
$pdo->exec("CREATE TEMPORARY TABLE zz_printers_scratch (name varchar PRIMARY KEY, is_receipt_printer boolean NOT NULL, is_utility_printer boolean NOT NULL)");
$pdo->exec("INSERT INTO zz_printers_scratch VALUES ('both', true, true), ('pass', false, true), ('plain', false, false), ('receipts', true, false)");
$dryRun = in_array('--dry-run', $argv, true);

$run = function () use ($argv): string {
    ob_start();
    include $argv[2] . '/migration.php';
    return ob_get_clean();
};
$snapshot = fn () => $pdo->query('SELECT * FROM zz_printers_scratch ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

$first = $run();
$afterFirst = $snapshot();
$columns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'zz_printers_scratch' ORDER BY ordinal_position")
    ->fetchAll(PDO::FETCH_COLUMN);
$column = $pdo->query("SELECT data_type, character_maximum_length, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'zz_printers_scratch' AND column_name = 'role'")
    ->fetch(PDO::FETCH_ASSOC) ?: null;

$second = null;
if (!$dryRun) {
    // The owner relabels printers between runs, receipt printers included; a second run must reset none of it.
    $pdo->exec("UPDATE zz_printers_scratch SET role = 'bar' WHERE name IN ('plain', 'receipts')");
    $second = $run();
}

echo json_encode(['first' => $first, 'second' => $second, 'afterFirst' => $afterFirst, 'rows' => $snapshot(), 'columns' => $columns, 'column' => $column]);
PHP);

        $command = sprintf(
            '%s %s %s %s%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->dir . '/harness.php'),
            escapeshellarg($root . '/migrations'),
            escapeshellarg($this->dir),
            $dryRun ? ' --dry-run' : ''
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
        $result = $this->migrate(false);

        $this->assertSame('bill', $result['afterFirst']['receipts']['role']);
        $this->assertSame('bill', $result['afterFirst']['both']['role'], 'a receipt printer that is also a utility printer is still bill');
        $this->assertSame('kitchen', $result['afterFirst']['pass']['role'], 'a utility printer is kitchen, not bill');
        $this->assertSame('kitchen', $result['afterFirst']['plain']['role']);
        $this->assertMatchesRegularExpression('/mapped to bill: 2\./', $result['first']);
    }

    public function test_it_writes_neither_legacy_boolean(): void
    {
        $result = $this->migrate(false);

        // After the first run AND after the second, which the owner has relabelled in between.
        foreach (['afterFirst', 'rows'] as $when) {
            $this->assertEquals(self::SEEDED, array_map(
                static fn (array $r) => [(bool) $r['is_receipt_printer'], (bool) $r['is_utility_printer']],
                $result[$when]
            ), $when);
        }
    }

    public function test_a_second_run_adds_nothing_and_resets_no_role(): void
    {
        $result = $this->migrate(false);

        $this->assertStringContainsString('is already there, so this run adds nothing', $result['second']);
        foreach (['plain', 'receipts', 'both'] as $name) {
            // `both` was not relabelled, so it must still be the bill the first run made it; the others stay bar.
            $this->assertSame(
                $name === 'both' ? 'bill' : 'bar',
                $result['rows'][$name]['role'],
                "the second run left the role of $name alone"
            );
        }
    }

    /** What the script's own DDL writes, read off the scratch table: the live column is the column test's business. */
    public function test_the_ddl_it_writes_is_a_not_null_varchar_16_defaulting_to_kitchen(): void
    {
        $column = $this->migrate(false)['column'];

        $this->assertIsArray($column, 'the script added a role column');
        $this->assertSame('character varying', $column['data_type']);
        $this->assertSame(16, (int) $column['character_maximum_length']);
        $this->assertSame('NO', $column['is_nullable']);
        $this->assertStringStartsWith("'kitchen'", (string) $column['column_default']);
    }

    public function test_a_dry_run_rolls_everything_back(): void
    {
        $result = $this->migrate(true);

        $this->assertStringContainsString('Dry run: rolled back, nothing written.', $result['first']);
        $this->assertStringContainsString('mapped to bill: 2.', $result['first'], 'it still did the work it rehearses');
        $this->assertSame(['name', 'is_receipt_printer', 'is_utility_printer'], $result['columns'], 'the column rolled back');
        $this->assertNull($result['column']);
        foreach ($result['afterFirst'] as $row) {
            $this->assertArrayNotHasKey('role', $row);
        }
    }
}
