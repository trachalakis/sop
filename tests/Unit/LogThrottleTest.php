<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Services\LogThrottle;
use PHPUnit\Framework\TestCase;

/** Pure unit: a real file in a directory of its own, and an injected clock, which is what makes the window testable. */
final class LogThrottleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sop-throttle-unit-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function stateFile(): string
    {
        return $this->dir . '/printer-log-throttle.log';
    }

    public function test_a_key_is_allowed_once_per_window_and_again_at_exactly_the_window(): void
    {
        $throttle = new LogThrottle($this->dir);

        $this->assertTrue($throttle->allow('k', 3600, 1000.0));
        $this->assertFalse($throttle->allow('k', 3600, 1000.0 + 1));
        $this->assertFalse($throttle->allow('k', 3600, 1000.0 + 3599.99));
        $this->assertTrue($throttle->allow('k', 3600, 1000.0 + 3600), 'exactly the window is allowed again');
        $this->assertFalse($throttle->allow('k', 3600, 1000.0 + 3601), 'and the window restarts from that call');
        $this->assertTrue($throttle->allow('other', 3600, 1000.0 + 1), 'keys are independent');
    }

    public function test_a_claim_reports_how_many_calls_were_suppressed_since_the_last_allowed_one(): void
    {
        $throttle = new LogThrottle($this->dir);

        $this->assertSame(0, $throttle->claim('k', 3600, 1000.0));
        $this->assertNull($throttle->claim('k', 3600, 1001.0));
        $this->assertNull($throttle->claim('k', 3600, 1002.0));
        $this->assertNull($throttle->claim('k', 3600, 1003.0));
        $this->assertSame(3, $throttle->claim('k', 3600, 1000.0 + 3600));
        $this->assertSame(0, $throttle->claim('k', 3600, 1000.0 + 7200), 'the count restarts after it is reported');
    }

    public function test_a_stamp_from_the_future_does_not_block_its_key(): void
    {
        // A clock stepped forward and back leaves a stamp ahead of now; trusting it blocks the key until time catches up.
        file_put_contents($this->stateFile(), json_encode(['k' => ['t' => 99999999999.0, 'n' => 0]]));

        $this->assertTrue((new LogThrottle($this->dir))->allow('k', 3600, 1000.0));
    }

    public function test_the_table_is_capped_and_a_flood_of_keys_evicts_the_oldest(): void
    {
        // This is WHY callers must not let a device mint keys: the cap works by eviction.
        $throttle = new LogThrottle($this->dir);
        $throttle->allow('legit', 3600, 1000.0);
        for ($i = 0; $i < 250; $i++) {
            $throttle->allow('spray' . $i, 3600, 1001.0 + $i);
        }

        $this->assertLessThanOrEqual(200, count(json_decode((string) file_get_contents($this->stateFile()), true)));
        $this->assertTrue($throttle->allow('legit', 3600, 1300.0), 'evicted, so it logs again');
    }

    public function test_a_corrupt_state_file_heals_itself(): void
    {
        file_put_contents($this->stateFile(), '{{{ not json');
        $throttle = new LogThrottle($this->dir);

        $this->assertTrue($throttle->allow('k', 3600, 1000.0));
        $this->assertFalse($throttle->allow('k', 3600, 1001.0));
    }

    public function test_an_unusable_directory_fails_open(): void
    {
        // A directory that is really a file: it cannot be created and nothing can be opened beneath it.
        file_put_contents($this->dir . '/afile', 'x');
        $throttle = new LogThrottle($this->dir . '/afile');

        $this->assertTrue($throttle->allow('k', 3600, 1000.0));
        $this->assertTrue($throttle->allow('k', 3600, 1001.0), 'a line that cannot be limited is logged, not lost');
    }
}
