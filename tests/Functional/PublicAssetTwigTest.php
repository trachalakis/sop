<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

/** `asset()` is only worth anything if it is registered and if the pages that needed it actually call it. */
final class PublicAssetTwigTest extends TestCase
{
    private const BUILDER = '/assets/js/receipt-builder.js';
    private const PAGES = [
        'src/templates/orders_app/print_order_receipt.twig',
        'src/templates/admin/view_order.twig',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function test_asset_is_registered_and_busts_on_the_real_builders_mtime(): void
    {
        $twig = $GLOBALS['test_container']->get(Twig::class);

        $rendered = $twig->getEnvironment()->createTemplate("{{ asset('" . self::BUILDER . "') }}")->render();

        $mtime = filemtime($this->root() . '/public' . self::BUILDER);
        $this->assertNotFalse($mtime, 'premise: the builder is on disk');
        $this->assertSame(self::BUILDER . '?v=' . dechex($mtime), $rendered);
    }

    public function test_both_bill_printing_pages_load_the_builder_through_asset(): void
    {
        foreach (self::PAGES as $page) {
            $source = (string) file_get_contents($this->root() . '/' . $page);
            // The script tags only, rather than the whole file: a failure here should read as one line, and this
            // also catches a second tag loading the builder some other way.
            preg_match_all('#<script[^>]*receipt-builder\.js[^>]*>#', $source, $tags);

            $this->assertSame(
                ['<script src="{{ asset(\'' . self::BUILDER . '\') }}">'],
                $tags[0],
                $page . ': the builder must load through asset(), never a hand-maintained ?v= that needs bumping'
            );
        }
    }
}
