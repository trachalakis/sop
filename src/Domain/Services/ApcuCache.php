<?php

declare(strict_types=1);

namespace Domain\Services;

/**
 * Clears the APCu store, where the GraphQL query cache lives: Admin\GraphQl keeps every
 * `useCachedResults=true` result for 43,200 seconds and every waiter app reads the floor's menu through it, so a
 * routing or menu write that does not clear it takes up to 12 hours to reach the floor.
 *
 * **The one mechanism for this assertion.** It replaced a function shadow in the test support that worked only
 * through PHP's namespace fallback, and so would have stopped counting - silently, with the test still green - the
 * day the production code it shadowed changed namespace. An injected collaborator cannot miss that way.
 *
 * Two things make it observable, because the clear itself is not: `apc.enable_cli` is 0 under PHPUnit, so nothing
 * stored survives to be seen cleared.
 */
final class ApcuCache
{
    /**
     * How many times clear() has run on this instance. The container shares one instance with every support class,
     * so a test reads this before and after a write and needs no double and no rebinding; production ignores it.
     */
    public int $clears = 0;

    /** True when the store was cleared, false when the extension is not loaded. */
    public function clear(): bool
    {
        $this->clears++;
        if (!function_exists('apcu_clear_cache')) {
            return false;
        }

        return apcu_clear_cache();
    }
}
