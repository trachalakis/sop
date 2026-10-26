<?php

declare(strict_types=1);

namespace Tests\Support {
    /** Counts the apcu_clear_cache() calls LanguageApiSupport::flush() makes. */
    final class ApcuSpy
    {
        public static int $clears = 0;
    }
}

namespace Application\Actions\Admin\Api\Languages {
    /**
     * Shadows the global function for code in this namespace only. It records the call and then does what the real
     * one would, so a test process behaves as production does wherever APCu is on.
     */
    function apcu_clear_cache(): bool
    {
        \Tests\Support\ApcuSpy::$clears++;

        return \function_exists('apcu_clear_cache') ? \apcu_clear_cache() : true;
    }
}
