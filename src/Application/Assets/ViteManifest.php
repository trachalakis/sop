<?php

declare(strict_types=1);

namespace Application\Assets;

use RuntimeException;

/**
 * Resolves Vite build entries (manifest keys such as "src/admin/shell.js")
 * to the public URLs of their JS file and every CSS file they need.
 */
final class ViteManifest
{
    private ?array $manifest = null;

    public function __construct(
        private string $manifestPath,
        private string $publicBase
    ) {
    }

    /** @return array{js: string, css: string[]} */
    public function resolve(string $entry): array
    {
        $manifest = $this->load();

        if (!isset($manifest[$entry])) {
            throw new RuntimeException(sprintf(
                "Vite entry '%s' is not in %s. Add it to frontend/vite.config.js and run: cd frontend && npm run build",
                $entry,
                $this->manifestPath
            ));
        }

        $css = [];
        $seen = [];
        $this->collectCss($manifest, $entry, $css, $seen);

        return [
            'js' => $this->publicBase . $manifest[$entry]['file'],
            'css' => array_values(array_unique($css)),
        ];
    }

    private function collectCss(array $manifest, string $key, array &$css, array &$seen): void
    {
        if (isset($seen[$key]) || !isset($manifest[$key])) {
            return;
        }
        $seen[$key] = true;

        foreach ($manifest[$key]['css'] ?? [] as $file) {
            $css[] = $this->publicBase . $file;
        }
        foreach ($manifest[$key]['imports'] ?? [] as $import) {
            $this->collectCss($manifest, $import, $css, $seen);
        }
    }

    private function load(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        if (!is_file($this->manifestPath)) {
            throw new RuntimeException(sprintf(
                'Vite manifest not found at %s. Run: cd frontend && npm ci && npm run build',
                $this->manifestPath
            ));
        }

        $data = json_decode((string) file_get_contents($this->manifestPath), true);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('Vite manifest at %s is not valid JSON', $this->manifestPath));
        }

        return $this->manifest = $data;
    }
}
