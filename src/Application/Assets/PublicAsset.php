<?php

declare(strict_types=1);

namespace Application\Assets;

use RuntimeException;

/**
 * Cache-busting URLs for the plain files under `public/` that no build step hashes — `vite_asset()`'s sibling for
 * everything outside the admin bundle's manifest.
 *
 * The query string is the file's modification time, so editing the file changes the URL and a till can never serve
 * a cached copy against a newer template. That is the whole point: the two bill-printing pages used to carry a
 * hand-maintained `?v=<date>` literal, and the next edit that forgot to bump it would have left a printer calling
 * functions a stale `receipt-builder.js` does not have.
 *
 * A path that is not on disk throws rather than rendering an un-busted URL, the way ViteManifest throws for a
 * missing build: a silently un-versioned asset is the failure this class exists to delete.
 */
final class PublicAsset
{
    public function __construct(private string $publicRoot)
    {
    }

    /** @param string $path the file's public URL, e.g. `/assets/js/receipt-builder.js` */
    public function url(string $path): string
    {
        $file = rtrim($this->publicRoot, '/') . '/' . ltrim($path, '/');
        $mtime = is_file($file) ? filemtime($file) : false;
        if ($mtime === false) {
            throw new RuntimeException(sprintf("Asset '%s' is not a file under %s", $path, $this->publicRoot));
        }

        return $path . '?v=' . dechex($mtime);
    }
}
