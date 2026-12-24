<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Live never removes an element with `data-live-ignore`. One whose id changes stays on the page beside its successor: a
 * row showing another attempt had two applause controls, the insights three "Pairs and teams". So such an element has no
 * changing id itself, or the element right around it has one too and goes with what is inside. No render on the server
 * can show the fault, it is in the browser's morph.
 */
final class LiveIgnoreGuardTest extends TestCase
{
    /** @var array<string, string> template => why its own id may stay */
    private const array OTHERWISE = [
        'filters/_sheet.html.twig' => 'the name of the page\'s sheet, always the same on a page',
        'listing_requests/_select_check.html.twig' => 'the offer\'s id: it changes only with the card around it, which has the same one (#marketplace-listing-...)',
        'puzzle/_popular_strip.html.twig' => 'the strip\'s name, always the same in its place; #puzzle-search-strips-... around it goes with a search',
    ];

    private const string CHANGING_ID = '~\sid="[^"]*\{\{~';

    /** A tag with whatever Twig stands in it */
    private const string TAG = '~<(?<name>[a-z][\w-]*)(?<attributes>(?:\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}|"(?:\{\{.*?\}\}|\{%.*?%\}|[^"])*"|[^>"])*)>~s';

    public function testAnIgnoredElementHasNoChangingIdOfItsOwn(): void
    {
        $ignored = 0;
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig')->sortByName() as $file) {
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());

            if (str_contains($template, 'data-live-ignore') === false) {
                continue;
            }

            preg_match_all(self::TAG, $template, $tags, PREG_SET_ORDER);

            foreach ($tags as $index => $tag) {
                if (preg_match('~\bdata-live-ignore\b~', $tag['attributes']) !== 1) {
                    continue;
                }

                $ignored++;

                if (preg_match(self::CHANGING_ID, $tag['attributes']) !== 1 || isset(self::OTHERWISE[$file->getRelativePathname()])) {
                    continue;
                }

                $around = $tags[$index - 1] ?? null;

                if (
                    $around === null
                    || preg_match(self::CHANGING_ID, $around['attributes']) !== 1
                    || str_contains($around['attributes'], 'data-live-ignore')
                    || preg_match('~' . preg_quote($around[0], '~') . '\s*' . preg_quote($tag[0], '~') . '~', $template) !== 1
                ) {
                    $found[] = $file->getRelativePathname() . ': <' . $tag['name'] . '>';
                }
            }
        }

        self::assertGreaterThan(20, $ignored, 'control: the ignored elements are still found');
        self::assertSame([], $found, 'Give the id to an element right around it, without data-live-ignore (templates/result_social/_compact_social.html.twig)');
    }
}
