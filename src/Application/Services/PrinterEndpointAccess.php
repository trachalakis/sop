<?php

declare(strict_types=1);

namespace Application\Services;

/**
 * What `PrinterEndpointKey::check()` decided about one request to a printer endpoint. Three states rather than a bool
 * so the caller can tell an endpoint that is open because nobody has configured a key from one that is open because the
 * request proved it holds the key, and say so in the log without reading the environment a second time.
 */
enum PrinterEndpointAccess
{
    /** No key is configured, so everything is allowed: the deployed state, and the one worth a standing warning. */
    case Unguarded;

    /** A key is configured and the request carried it. */
    case Keyed;

    /** A key is configured and the request did not carry it. */
    case Refused;
}
