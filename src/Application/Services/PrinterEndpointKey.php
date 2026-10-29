<?php

declare(strict_types=1);

namespace Application\Services;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The guard for the two endpoints the printers call themselves (`/printers/status`, `/printers/sdp`).
 *
 * It is inert until PRINTER_ENDPOINT_KEY is set: the devices are configured on the hardware, so a guard that rejected
 * unconfigured devices would stop all printing until someone walked to each one. Unset or empty means every request is
 * allowed, exactly as before. Set means the request must carry a matching `?k=`, in the URL because Epson Server Direct
 * Print lets you configure the server URL and little else.
 *
 * It is a service the actions call rather than middleware, so a route registered outside the middleware's group cannot
 * bypass it and the actions can be tested directly.
 */
final class PrinterEndpointKey
{
    public static function isAllowed(ServerRequestInterface $request): bool
    {
        $configuredKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? '';
        if (!is_string($configuredKey) || $configuredKey === '') {
            return true;
        }

        // `?k[]=x` makes k an array, and a string comparison against one is a fatal in PHP 8.4.
        $given = $request->getQueryParams()['k'] ?? null;
        if (!is_string($given)) {
            return false;
        }

        return hash_equals($configuredKey, $given);
    }
}
