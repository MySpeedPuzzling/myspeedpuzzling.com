<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Never a comma (nor a point) between the thousands: "18380", from 100000 "1 234 567" (Value\PlainNumber). A template
 * prints a number with `|plain_number`, a script with plainNumber() of assets/plain_number.js. `format_number`
 * writes "18,380" in English and "18.380" in German. A rounded one with its plus has a space: "12 500+" (`|rounded_down`).
 *
 * A price goes through `|price_in(currency)` (Value\PriceText), a script's through plainPrice().
 *
 * The numbers here only fall: fewer than the number is fine, more or a new file is not. The admin is not looked at.
 */
final class ThousandsGuardTest extends TestCase
{
    /** @var array<string, array{int, string}> template => how many at most, and why they stay */
    private const array STAY = [
        '_achievement_info_modal.html.twig' => [1, 'the number on a medal, always four digits'],
        'competitor_page/_round.html.twig' => [1, 'a place in words ("3rd")'],
        'components/Players/Facts.html.twig' => [1, 'a value with decimals'],
        'insights/frames/pairs.html.twig' => [2, 'a value with decimals'],
        'insights/frames/rating.html.twig' => [9, 'a value with decimals'],
        'insights/frames/top.html.twig' => [1, 'a value with decimals'],
        'methodology/index.html.twig' => [3, 'a value with decimals'],
        'my_data/_results.html.twig' => [1, 'a value with decimals'],
        'puzzle_result/_pace.html.twig' => [2, 'a value with decimals'],
        'puzzled/_macros.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_community.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_pieces.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_single.html.twig' => [1, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_speed.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'result_page/month.html.twig' => [1, 'a place in words ("3rd")'],
        'round_results/_official_row.html.twig' => [1, 'a place in words ("3rd")'],
    ];

    /** @var array<string, int> template => how many at most: the search, not moved yet */
    private const array NOT_YET = [
        // Another session's
        'site_search/_filters.html.twig' => 1,
        'site_search/_results.html.twig' => 1,
    ];

    /** @var array<string, string> script => why it writes numbers itself */
    private const array SCRIPTS = [
        'plain_number.js' => 'the one for scripts',
        'controllers/barcode_scanner_controller.js' => 'the zoom, a value with decimals',
        'controllers/store_subscription_controller.js' => 'prices and lengths with their unit',
        'analytics-studio/format.js' => 'the page for commentators, moves with the Studio',
        'puzzled/story_controller.js' => 'Puzzled 2026: waits for a decision',
    ];

    private const string TEMPLATES = __DIR__ . '/../templates';
    private const string ASSETS = __DIR__ . '/../assets';

    public function testNoTemplateWritesACommaBetweenTheThousands(): void
    {
        $tooMany = [];

        foreach (new Finder()->files()->in(self::TEMPLATES)->exclude('admin')->name('*.twig')->sortByName() as $file) {
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());
            $found = (int) preg_match_all('~\|\s*format_number\b~', $template);
            $path = $file->getRelativePathname();

            if ($found > (self::STAY[$path][0] ?? self::NOT_YET[$path] ?? 0)) {
                $tooMany[$path] = $found;
            }
        }

        self::assertSame([], $tooMany, 'Print the number with |plain_number');
    }

    /**
     * Twig's `format_currency` writes "€1,200", and a price put together by hand ("1250.5 EUR") has the decimal sign of no
     * language. The prices of vouchers (gift_membership) come written from GiftVoucherCurrency, those of memberships from Stripe.
     */
    public function testEveryPriceOfAnOfferIsWrittenInOnePlace(): void
    {
        $byHand = [];

        foreach (new Finder()->files()->in(self::TEMPLATES)->exclude('admin')->notName('gift_membership.html.twig')->name('*.twig')->sortByName() as $file) {
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());

            if (preg_match('~\|\s*format_currency\b|(?:price|sum)\b\s*\~\s*[\'"] ?[\'"]\s*\~|\{\{-?\s*(?:sum|(?:\w+\.)+(?:price|\w+Price))\s*-?\}\}~i', $template) === 1) {
                $byHand[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $byHand, 'Write the price with |price_in(currency)');
    }

    public function testNoScriptFormatsNumbersItself(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(self::ASSETS)->name('*.js')->sortByName() as $file) {
            if (str_contains($file->getContents(), 'Intl.NumberFormat')) {
                $found[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], array_values(array_diff($found, array_keys(self::SCRIPTS))), 'Use plainNumber() of assets/plain_number.js');
    }
}
