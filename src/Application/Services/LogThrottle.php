<?php

declare(strict_types=1);

namespace Application\Services;

/**
 * "Once per key per window", for log lines that would otherwise repeat on every poll of a device.
 *
 * It is a file rather than APCu on purpose: APCu is off under the CLI (`apc.enable_cli=0`), so a limiter built on it
 * would let every call through in the tests and could not be proved to limit anything.
 *
 * The file lives beside the log it guards (`logs/`, see app/dependencies.php), not in the system temp dir: the same
 * process writes both with the same permissions, so there is no second OS user to be locked out and no world-writable
 * directory in which to pre-create or symlink the path.
 *
 * KEYS MUST NOT BE DEVICE-CONTROLLED. One JSON file holds every key and is capped, and when the cap is hit the oldest
 * keys are evicted, which would let a caller that can mint keys push a legitimate one out and make it log again at once.
 * Callers therefore key on things the database or the code fixes (a resolved printer's name, a constant), and bucket
 * anything the device sent into a small fixed keyspace.
 */
final class LogThrottle
{
    private const MAX_KEYS = 200;

    /** An entry older than this is forgotten whatever its window was; the longest window in use is an hour. */
    private const FORGET_AFTER_SECONDS = 86400;

    private string $file;

    public function __construct(string $directory)
    {
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $this->file = rtrim($directory, '/') . '/printer-log-throttle.log';
    }

    public function allow(string $key, int $windowSeconds = 3600, ?float $now = null): bool
    {
        return $this->claim($key, $windowSeconds, $now) !== null;
    }

    /**
     * Null when this key was already allowed within the last `$windowSeconds` (and counts the call as suppressed);
     * otherwise records it as allowed now and returns how many calls were suppressed since the last one that was, so a
     * line can say "and N more". A call exactly `$windowSeconds` after the last is allowed.
     *
     * If the state cannot be read or written it returns 0, allowed: an unthrottled line is better than a lost one,
     * because these lines are the only capture of a payload nobody has seen.
     */
    public function claim(string $key, int $windowSeconds = 3600, ?float $now = null): ?int
    {
        $now ??= microtime(true);
        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            return 0;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return 0;
            }

            $decoded = json_decode((string) stream_get_contents($handle), true);
            $table = [];
            foreach (is_array($decoded) ? $decoded : [] as $name => $entry) {
                $t = is_array($entry) ? ($entry['t'] ?? null) : null;
                // A stamp from the future (a clock stepped forward and back) would block its key until the clock caught
                // up, so it is forgotten rather than trusted.
                if ((is_int($t) || is_float($t)) && $now - $t >= 0 && $now - $t < self::FORGET_AFTER_SECONDS) {
                    $table[$name] = ['t' => (float) $t, 'n' => max(0, (int) ($entry['n'] ?? 0))];
                }
            }

            $entry = $table[$key] ?? null;
            if ($entry !== null && $now - $entry['t'] < $windowSeconds) {
                $table[$key]['n']++;
                $this->write($handle, $table);

                return null;
            }

            $suppressed = $entry['n'] ?? 0;
            $table[$key] = ['t' => $now, 'n' => 0];
            if (count($table) > self::MAX_KEYS) {
                uasort($table, static fn ($a, $b) => $a['t'] <=> $b['t']);
                $table = array_slice($table, -self::MAX_KEYS, null, true);
            }
            $this->write($handle, $table);

            return $suppressed;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private function write($handle, array $table): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($table));
        fflush($handle);
    }
}
