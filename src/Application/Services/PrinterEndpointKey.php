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
    /**
     * The one definition of "is a key configured": unset, empty, or not a string all mean no. `.env.example` ships
     * `PRINTER_ENDPOINT_KEY=""`, so merely being present in the environment must not count as configured.
     *
     * Published as a question of its own because the Printers page has to answer it with no request in hand: a key
     * set here but missing from one device's two URLs makes that printer read dead for ever and every test page for
     * it sit queued, which nothing else on that page can tell apart from a real outage (spec
     * 2026-10-30-printers-page-design 1.2). A second copy of the three-way test is the one thing that could drift
     * from the guard it describes, so there is exactly this one.
     */
    public static function isConfigured(): bool
    {
        $configuredKey = $_ENV['PRINTER_ENDPOINT_KEY'] ?? '';

        return is_string($configuredKey) && $configuredKey !== '';
    }

    public static function check(ServerRequestInterface $request): PrinterEndpointAccess
    {
        if (!self::isConfigured()) {
            return PrinterEndpointAccess::Unguarded;
        }
        // isConfigured() has just established that this is a non-empty string.
        $configuredKey = (string) $_ENV['PRINTER_ENDPOINT_KEY'];

        // `?k[]=x` makes k an array, and a string comparison against one is a fatal in PHP 8.4.
        $given = $request->getQueryParams()['k'] ?? null;
        if (!is_string($given)) {
            return PrinterEndpointAccess::Refused;
        }

        return hash_equals($configuredKey, $given) ? PrinterEndpointAccess::Keyed : PrinterEndpointAccess::Refused;
    }
}
