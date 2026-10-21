<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Assets\ViteManifest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ViteManifestTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/vite-manifest-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function write(array $manifest): string
    {
        $path = $this->dir . '/manifest.json';
        file_put_contents($path, json_encode($manifest));
        return $path;
    }

    public function test_resolves_js_and_css_including_imported_chunks(): void
    {
        $path = $this->write([
            'src/admin/shell.js' => ['file' => 'assets/shell-a1.js', 'css' => ['assets/shell-b2.css'], 'isEntry' => true],
            'src/admin/sections/tables/main.js' => ['file' => 'assets/tables-c3.js', 'css' => ['assets/tables-d4.css'], 'imports' => ['_vendor-e5.js'], 'isEntry' => true],
            '_vendor-e5.js' => ['file' => 'assets/vendor-e5.js', 'css' => ['assets/vendor-f6.css']],
        ]);
        $manifest = new ViteManifest($path, '/assets/admin/dist/');

        $this->assertSame(
            ['js' => '/assets/admin/dist/assets/shell-a1.js', 'css' => ['/assets/admin/dist/assets/shell-b2.css']],
            $manifest->resolve('src/admin/shell.js')
        );
        $this->assertSame(
            ['js' => '/assets/admin/dist/assets/tables-c3.js', 'css' => ['/assets/admin/dist/assets/tables-d4.css', '/assets/admin/dist/assets/vendor-f6.css']],
            $manifest->resolve('src/admin/sections/tables/main.js')
        );
    }

    public function test_missing_manifest_throws_with_build_command(): void
    {
        $manifest = new ViteManifest($this->dir . '/nope.json', '/assets/admin/dist/');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/npm run build/');
        $manifest->resolve('src/admin/shell.js');
    }

    public function test_unknown_entry_throws(): void
    {
        $manifest = new ViteManifest($this->write(['src/admin/shell.js' => ['file' => 'a.js']]), '/assets/admin/dist/');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/src\/admin\/other\.js/');
        $manifest->resolve('src/admin/other.js');
    }
}
