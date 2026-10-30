<?php

declare(strict_types=1);

namespace Application\Services;

/**
 * "Once per key per window", for log lines that would otherwise repeat on every poll of a device.
 *
 * It is a file rather than APCu on purpose: APCu is off under the CLI (`apc.enable_cli=0`), so a limiter built on it
 * would let every call through in the tests and could not be proved to limit anything. A file behaves the same under
 * PHP-FPM and the CLI. One JSON file holds every key, so a caller that invents keys (the key here can be a
 * device-supplied `ID`) cannot create files without bound; the table is pruned of expired keys on every call and capped.
 */
final class LogThrottle
{
    private const MAX_KEYS = 200;

    private string $file;

    public function __construct(?string $directory = null)
    {
        $directory ??= sys_get_temp_dir() . '/sop-log-throttle';
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $this->file = $directory . '/throttle.json';
    }

    /**
     * True when this key has not been allowed within the last `$windowSeconds`, and records it as allowed now. If the
     * state cannot be read or written it returns true: an unthrottled log line is better than a lost one, and these
     * lines are the only capture of a payload nobody has seen.
     */
    public function allow(string $key, int $windowSeconds = 3600, ?float $now = null): bool
    {
        $now ??= microtime(true);
        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            return true;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return true;
            }

            $decoded = json_decode((string) stream_get_contents($handle), true);
            $table = is_array($decoded) ? $decoded : [];

            // Prune what has expired, whatever its own window was: the longest window in use is an hour, and a stale
            // entry only ever errs towards logging again.
            $table = array_filter($table, static fn ($t) => is_float($t) || is_int($t) ? $now - $t < 86400 : false);

            $last = $table[$key] ?? null;
            if ($last !== null && $now - $last < $windowSeconds) {
                return false;
            }

            $table[$key] = $now;
            if (count($table) > self::MAX_KEYS) {
                asort($table);
                $table = array_slice($table, -self::MAX_KEYS, null, true);
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($table));
            fflush($handle);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
