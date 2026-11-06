<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The GraphQL documents the floor sends, read out of the templates that send them, so a test runs the text that
 * ships and not a copy of it.
 *
 * Deliberately NOT a general extractor for template literals (spec 2026-11-01-routing-moves-to-menu-admin-design
 * section 2 puts that out of scope): it knows a fixed list of sites, finds each by an anchor that must occur exactly
 * once in its file, takes the backtick literal around the anchor, and substitutes the only two interpolations those
 * literals contain. Any other `${...}` is refused rather than guessed at, so a template that grows a third one fails
 * loudly here instead of validating a document nobody sends.
 *
 * Why read the file at all: a copy held in a test is a second source of truth. The bug this exists for (a document
 * asking for `hasReceiptPrinter`, which makes graphql-php reject the whole thing and the screen print a blank sheet)
 * lived in a template and nothing a test held would have noticed.
 */
final class FloorQueries
{
    /** The live sites that are Vue sources and not templates: the take-away menu read, and its order read. */
    public const TAKE_OUT_MENU = 'take_out_app/menu.js';
    public const TAKE_OUT_ORDER = 'take_out_app/useTakeoutPrint.js';

    /** The per-item queries that route paper. `kind` is what the document is asked about: a menu or an order. */
    public const LIVE = [
        'orders_app/create_order.twig' => ['file' => 'orders_app/create_order.twig', 'anchor' => 'menuSections (menu: "${this.menuName}")', 'kind' => 'menu'],
        'orders_app/update_order.twig#menu' => ['file' => 'orders_app/update_order.twig', 'anchor' => 'menuSections (menu: "Default")', 'kind' => 'menu'],
        'orders_app/update_order.twig#order' => ['file' => 'orders_app/update_order.twig', 'anchor' => 'order (id: ${id})', 'kind' => 'order'],
        'users_app/create_order.twig' => ['file' => 'users_app/create_order.twig', 'anchor' => 'menuSections (menu: "Stuff")', 'kind' => 'menu'],
        // The take-away new-order flow moved off its template into the Vue section; the query text now lives in menu.js
        // (a path relative to src/templates, like every other site here).
        self::TAKE_OUT_MENU => ['file' => '../../frontend/src/users/sections/take-out/menu.js', 'anchor' => 'menuSections(menu: "Take Out")', 'kind' => 'menu'],
        // The take-away editor and the reprint share ONE order read, which moved off update_order.twig into the composable
        // (`orderQuery` in useTakeoutPrint.js); the anchor is its only `order(id: ${id})`.
        self::TAKE_OUT_ORDER => ['file' => '../../frontend/src/users/sections/take-out/useTakeoutPrint.js', 'anchor' => 'order(id: ${id})', 'kind' => 'order'],
    ];

    /** Requested and consumed by nothing that routes: aliased for consistency, and still has to be a valid document. */
    public const DEAD = [
        'orders_app/print_order_receipt.twig' => ['file' => 'orders_app/print_order_receipt.twig', 'anchor' => 'order (id: ${id})', 'kind' => 'order'],
        'orders_app/order_payment.twig' => ['file' => 'orders_app/order_payment.twig', 'anchor' => 'order (id: ${id})', 'kind' => 'order'],
        'admin/view_order.twig' => ['file' => 'admin/view_order.twig', 'anchor' => 'order (id: ${id})', 'kind' => 'order'],
    ];

    /**
     * The one query that is not about routing but was rejected whole: it asks for the top-level `printers` list
     * (which must not be aliased) and for `menuItems`, which the same document loses when it is rejected.
     */
    public const CATCH_OF_THE_DAY = ['file' => 'orders_app/catch_of_the_day.twig', 'anchor' => 'menuItems {', 'kind' => 'none'];

    /** @return array<string, array{file: string, anchor: string, kind: string}> */
    public static function all(): array
    {
        return self::LIVE + self::DEAD + ['orders_app/catch_of_the_day.twig' => self::CATCH_OF_THE_DAY];
    }

    /**
     * The document at a site, with its interpolations filled in.
     *
     * @param array{file: string, anchor: string, kind: string} $site
     */
    public static function document(array $site, string $menu = 'Default', int|string $orderId = 1): string
    {
        $source = file_get_contents(self::path($site['file']));
        if ($source === false) {
            throw new \RuntimeException('cannot read ' . $site['file']);
        }

        return self::fromSource($source, $site, $menu, $orderId);
    }

    /** The reading itself, on text given: how a test constructs a template that breaks it. */
    public static function fromSource(string $source, array $site, string $menu = 'Default', int|string $orderId = 1): string
    {
        $seen = substr_count($source, $site['anchor']);
        if ($seen !== 1) {
            throw new \RuntimeException(sprintf('anchor %s occurs %d times in %s; it must occur exactly once', $site['anchor'], $seen, $site['file']));
        }
        $at = strpos($source, $site['anchor']);
        $open = strrpos(substr($source, 0, $at), '`');
        $close = strpos($source, '`', $at);
        if ($open === false || $close === false) {
            throw new \RuntimeException('no backtick literal around the anchor in ' . $site['file']);
        }
        $document = substr($source, $open + 1, $close - $open - 1);

        $document = str_replace('${this.menuName}', $menu, $document);
        $document = str_replace('${id}', (string) $orderId, $document);
        // Any `${` left is one this reader does not know. Tested on its own, not as a balanced `${...}`: a nested template
        // literal or an escaped backtick inside an interpolation cuts the slice short, and the cut one has no closing brace.
        if (str_contains($document, '${')) {
            throw new \RuntimeException(sprintf('%s: the query holds an interpolation this reader does not know (or a nested or escaped backtick cut it short): %s', $site['file'], trim(substr($document, (int) strpos($document, '${'), 60))));
        }
        $trimmed = trim($document);
        if (!str_starts_with($trimmed, '{') || !str_ends_with($trimmed, '}')) {
            throw new \RuntimeException(sprintf('%s: the text around the anchor %s is not a GraphQL selection ({ ... }); the template literal was probably cut short by an escaped or nested backtick', $site['file'], $site['anchor']));
        }
        if ($site['kind'] === 'menu') {
            // The queries name their menu as a literal ('Default', 'Stuff', 'Take Out'): point it at the test's own.
            $document = preg_replace('/menu: "[^"]*"/', 'menu: "' . $menu . '"', $document, -1, $count);
            if ($count !== 1) {
                throw new \RuntimeException($site['file'] . ': expected exactly one menu argument, found ' . $count);
            }
        }

        return $document;
    }

    /** The template's own text, for a test that has to say what a line of it holds. */
    public static function source(string $file): string
    {
        return (string) file_get_contents(self::path($file));
    }

    private static function path(string $file): string
    {
        return __DIR__ . '/../../src/templates/' . $file;
    }
}
