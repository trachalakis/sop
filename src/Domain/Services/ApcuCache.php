<?php

declare(strict_types=1);

namespace Domain\Services;

/**
 * Clears the APCu store, where the GraphQL query cache lives: Admin\GraphQl keeps every
 * `useCachedResults=true` result for 43,200 seconds and every waiter app reads the floor's menu through it, so a
 * routing or menu write that does not clear it takes up to 12 hours to reach the floor.
 *
 * It is a class with one method so that a test can prove a write path **reaches** the clear, which a search of the
 * source for `apcu_clear_cache` cannot: `if (false && function_exists(...))` would satisfy that search. For the same
 * reason clear() reports whether it ran - the clear itself has no observable effect under PHPUnit, because
 * `apc.enable_cli` is 0, but the return value distinguishes "called it" from "skipped it".
 */
class ApcuCache
{
    /** True when the store was cleared, false when the extension is not loaded. */
    public function clear(): bool
    {
        if (!function_exists('apcu_clear_cache')) {
            return false;
        }

        return apcu_clear_cache();
    }
}
