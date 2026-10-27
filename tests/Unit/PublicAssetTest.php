<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Assets\PublicAsset;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PublicAssetTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/public-asset-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/assets/js', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/assets/js/*') ?: []);
        rmdir($this->dir . '/assets/js');
        rmdir($this->dir . '/assets');
        rmdir($this->dir);
    }

    private function write(string $contents = 'x'): string
    {
        $file = $this->dir . '/assets/js/receipt-builder.js';
        file_put_contents($file, $contents);
        return $file;
    }

    public function test_the_url_is_the_path_plus_the_files_modification_time(): void
    {
        $file = $this->write();
        touch($file, 1_700_000_000);
        clearstatcache(true, $file);

        $this->assertSame(
            '/assets/js/receipt-builder.js?v=' . dechex(1_700_000_000),
            (new PublicAsset($this->dir))->url('/assets/js/receipt-builder.js')
        );
    }

    public function test_editing_the_file_changes_the_url_with_no_template_edit(): void
    {
        // The whole point: the two bill pages used to carry a hand-maintained ?v= literal, so an edit that forgot
        // to bump it served a till a stale builder.
        $file = $this->write();
        $asset = new PublicAsset($this->dir);
        touch($file, 1_700_000_000);
        clearstatcache(true, $file);
        $before = $asset->url('/assets/js/receipt-builder.js');

        touch($file, 1_700_000_061);
        clearstatcache(true, $file);
        $after = $asset->url('/assets/js/receipt-builder.js');

        $this->assertNotSame($before, $after);
        $this->assertStringStartsWith('/assets/js/receipt-builder.js?v=', $after);
    }

    public function test_the_same_file_keeps_the_same_url(): void
    {
        $file = $this->write();
        touch($file, 1_700_000_000);
        clearstatcache(true, $file);
        $asset = new PublicAsset($this->dir);

        $this->assertSame($asset->url('/assets/js/receipt-builder.js'), $asset->url('/assets/js/receipt-builder.js'), 'an untouched file keeps its URL');
        $this->assertSame('/assets/js/receipt-builder.js?v=' . dechex(1_700_000_000), $asset->url('/assets/js/receipt-builder.js'));
    }

    public function test_a_path_that_is_not_a_file_throws_naming_it(): void
    {
        $asset = new PublicAsset($this->dir);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('#/assets/js/nope\.js#');
        $asset->url('/assets/js/nope.js');
    }

    public function test_a_directory_is_not_an_asset(): void
    {
        $asset = new PublicAsset($this->dir);
        $this->expectException(RuntimeException::class);
        $asset->url('/assets/js');
    }
}
