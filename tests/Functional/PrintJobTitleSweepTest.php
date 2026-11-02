<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;

/**
 * Every template that POSTs to `/admin/print-jobs/create` sends a `title` in the body it builds (spec
 * 2026-11-02-print-queue-page 1.3). The server accepts a job without one forever -- a stale cached bundle must keep
 * printing -- so nothing at runtime notices a caller that forgot, and the queue page quietly falls back to
 * "printer + id + time" for every ticket it prints. This is the thing that notices.
 *
 * The idiom is `FloorQueries`': a fixed list of sites found by name, with the number of POSTs each file makes, read
 * from the template SOURCE (no rendering -- that needs sessions and fixtures this does not want). Drift in any
 * direction fails with the instruction to fix it: a new caller not on the list, a listed file whose count moved, a
 * listed file that stopped posting, and above all a body with no `title`.
 *
 * It reads the first inline object literal after the URL and looks for a `title` key inside it. It cannot judge that
 * the title is GOOD (that is for a person reading the queue page); it cannot be fooled by `title` appearing elsewhere
 * in the file, which is why it reads the body and not the file.
 *
 * No database: plain TestCase.
 */
final class PrintJobTitleSweepTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../src/templates/';

    /** file (under src/templates) => how many `print-jobs/create` POSTs it makes. */
    private const CALLERS = [
        'admin/predict.twig' => 1,
        'admin/print_recipe.twig' => 1,
        'admin/view_order.twig' => 1,
        'orders_app/create_order.twig' => 1,
        'orders_app/print_order_receipt.twig' => 1,
        'orders_app/update_order.twig' => 2,
        'shopping_lists_app/update_shopping_list.twig' => 1,
        'take_out_app/create_order.twig' => 1,
        'take_out_app/homepage.twig' => 1,
        'take_out_app/update_order.twig' => 1,
        'users_app/create_order.twig' => 1,
    ];

    /**
     * Files that name the endpoint without calling it. `orders_app/order_payment.twig` says in a comment that it does
     * NOT print. If it ever starts to, move it to CALLERS and give it a title.
     */
    private const MENTIONS_ONLY = [
        'orders_app/order_payment.twig',
    ];

    private const FIX = ' -- add `title: <human line>` to the body of every POST to /admin/print-jobs/create, built in the page\'s JS from its live values'
        . ' (e.g. `Λογαριασμός · Τραπέζι ${n}`), and list the file in PrintJobTitleSweepTest::CALLERS. A data string, not a `|_` literal.';

    /** @return string[] template paths relative to src/templates that contain the endpoint's name at all */
    private static function filesNamingTheEndpoint(): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), 'print-jobs/create')) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT)));
            }
        }
        sort($found);

        return $found;
    }

    /**
     * The inline object literal of each quoted-URL POST in $source.
     *
     * @return string[] the text between (and including) the braces of each body
     */
    private static function bodies(string $source, string $file): array
    {
        $bodies = [];
        preg_match_all('~([\'"`])/admin/print-jobs/create\1~', $source, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$text, $at]) {
            $from = $at + strlen($text);
            $open = strpos($source, '{', $from);
            if ($open === false || trim(substr($source, $from, $open - $from), " \t\r\n,") !== '') {
                self::fail($file . ' POSTs to /admin/print-jobs/create with a body that is not an inline object literal, so the sweep cannot see whether it has a title'
                    . ' -- write the body inline as `{ printer, xml, title }`, or teach this sweep the new shape.');
            }
            $depth = 0;
            $length = strlen($source);
            for ($i = $open; $i < $length; $i++) {
                if ($source[$i] === '{') {
                    $depth++;
                } elseif ($source[$i] === '}' && --$depth === 0) {
                    $bodies[] = substr($source, $open, $i - $open + 1);
                    continue 2;
                }
            }
            self::fail($file . ': the body after /admin/print-jobs/create never closes');
        }

        return $bodies;
    }

    public function test_the_known_callers_and_the_files_that_only_mention_the_endpoint_are_the_whole_set(): void
    {
        $expected = array_merge(array_keys(self::CALLERS), self::MENTIONS_ONLY);
        sort($expected);

        $found = self::filesNamingTheEndpoint();

        $this->assertSame(
            [],
            array_values(array_diff($found, $expected)),
            'a template that is not in the sweep names /admin/print-jobs/create' . self::FIX
        );
        $this->assertSame(
            [],
            array_values(array_diff($expected, $found)),
            'a file the sweep lists no longer names /admin/print-jobs/create -- remove it from the sweep'
        );
    }

    public function test_each_known_caller_posts_the_number_of_times_the_sweep_expects(): void
    {
        foreach (self::CALLERS as $file => $count) {
            $source = (string) file_get_contents(self::ROOT . $file);
            $this->assertCount(
                $count,
                self::bodies($source, $file),
                $file . ' makes a different number of /admin/print-jobs/create POSTs than the sweep expects' . self::FIX
            );
        }
    }

    public function test_the_mention_only_files_really_do_not_post(): void
    {
        foreach (self::MENTIONS_ONLY as $file) {
            $this->assertSame(
                [],
                self::bodies((string) file_get_contents(self::ROOT . $file), $file),
                $file . ' now POSTs to /admin/print-jobs/create' . self::FIX
            );
        }
    }

    public function test_every_body_sent_to_print_jobs_create_carries_a_title(): void
    {
        $missing = [];
        foreach (self::CALLERS as $file => $_) {
            foreach (self::bodies((string) file_get_contents(self::ROOT . $file), $file) as $n => $body) {
                if (!self::hasTitleKey($body)) {
                    $missing[] = $file . ' (POST #' . ($n + 1) . ')';
                }
            }
        }

        $this->assertSame(
            [],
            $missing,
            'these POSTs to /admin/print-jobs/create send no `title`, so the queue page can only show "printer + id + time" for what they print' . self::FIX
        );
    }

    /** The control: the key test above would pass vacuously if hasTitleKey said yes to everything. */
    public function test_the_title_detector_tells_a_body_with_a_title_from_one_without(): void
    {
        $this->assertTrue(self::hasTitleKey("{ printer: printer.name, xml, title: `T \${n}` }"));
        $this->assertTrue(self::hasTitleKey("{\n  printer: p.name,\n  xml,\n  title,\n}"));
        $this->assertFalse(self::hasTitleKey('{ printer: printer.name, xml }'));
        $this->assertFalse(self::hasTitleKey('{ printer: printer.name, xml: subtitle }'));
        $this->assertFalse(self::hasTitleKey('{ printer: printer.name, xml: title }'), 'a value called title is not a key called title');
    }

    private static function hasTitleKey(string $body): bool
    {
        return preg_match('~[{,]\s*title\s*(:|,|})~', $body) === 1;
    }
}
