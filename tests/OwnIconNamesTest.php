<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\OwnIcons;
use Symfony\Component\Finder\Finder;

/**
 * `own_icon()` throws on an unknown name, but only when its line is rendered. Here every name written in a template is
 * checked without rendering: `own_icon('wish')`, both sides of a condition, the values of a map. A name that is a
 * variable is left to the render. And the dictionary in docs/design-system/icons.md lists exactly the icons there are.
 */
final class OwnIconNamesTest extends TestCase
{
    /** The first argument of own_icon(): strings, brackets with anything in them, or anything else up to the comma. */
    private const string FIRST_ARGUMENT = <<<'REGEX'
        ~own_icon\(\s*((?:'[^']*'|"[^"]*"|(\((?:[^()]++|(?2))*\))|(\[(?:[^\[\]]++|(?3))*\])|(\{(?:[^{}]++|(?4))*\})|[^'"()\[\]{},])++)~
        REGEX;

    public function testEveryIconNameInTheTemplatesExists(): void
    {
        $scanned = 0;
        $unknown = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $template) {
            $scanned++;

            foreach ($this->iconNames($template->getContents()) as $name) {
                if (!isset(OwnIcons::DRAWINGS[$name])) {
                    $unknown[] = $template->getRelativePathname() . ': ' . $name;
                }
            }
        }

        self::assertGreaterThan(100, $scanned, 'The scan found almost no templates');
        self::assertSame([], $unknown, 'own_icon() with a name that is not in OwnIcons::DRAWINGS');
    }

    /** Lists hand their names to _icon_named.html.twig: a bare one there is one of our own too. */
    public function testEveryBareNameInAListExists(): void
    {
        // Names of the apps' own menu, and the applause hand that has a partial of its own
        $others = ['puzzle/_popular_row.html.twig: add', 'puzzle/_popular_row.html.twig: stopwatch', 'notifications/_event.html.twig: applause'];
        $scanned = 0;
        $unknown = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $template) {
            preg_match_all('~(?:\b|_)icon(?::| =) \'([a-z]+)\'~', $template->getContents(), $names);

            foreach ($names[1] as $name) {
                $scanned++;

                if (!isset(OwnIcons::DRAWINGS[$name])) {
                    $unknown[] = $template->getRelativePathname() . ': ' . $name;
                }
            }
        }

        self::assertGreaterThan(5, $scanned, 'The scan found almost no lists');
        self::assertSame([], array_values(array_diff($unknown, $others)), 'A name that is not in OwnIcons::DRAWINGS');
    }

    public function testTheScanFindsTheNames(): void
    {
        self::assertSame(
            ['hart', 'photo', 'solved', 'times', 'pair', 'team', 'wish', 'fav'],
            $this->iconNames(<<<'TWIG'
                {{ own_icon('hart') }} {{ own_icon( "photo", 'off', 'me-1') }}
                {{ own_icon(who == 'me' ? 'solved' : 'times', on ? 'on' : 'off') }}
                {{ own_icon({2: 'pair', 3: 'team'}[size|default(2)], 'on') }}
                {{ own_icon((a and b('x', 1)) ? 'wish' : 'fav') }}
                {{ own_icon(icon, 'line') }}
                TWIG),
        );
    }

    /** The gap to the word is the one margin of _own-icons.scss; a blank behind the icon would make it wider here and there. */
    public function testNoBlankFollowsAnIconThatHasAMargin(): void
    {
        // The stopwatch is not touched before the event season of February 2027 is over; the lines of the other two are being
        // changed elsewhere, take their blank out next time
        $others = ['stopwatch.html.twig', 'my_fields/_add_form_block.html.twig', 'puzzle_detail.html.twig'];
        $scanned = 0;
        $blank = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $template) {
            $scanned += preg_match_all('~own_icon\([^\n)]*\bme-1\b[^\n)]*\) ?-?\}\}~', $template->getContents());

            if (preg_match('~own_icon\([^\n)]*\bme-1\b[^\n)]*\) ?(\}\}\s|-\}\}\s*\{%[^\n]*[^-]%\}\s)~', $template->getContents()) === 1) {
                $blank[] = $template->getRelativePathname();
            }
        }

        self::assertGreaterThan(200, $scanned, 'The scan found almost no icons');
        self::assertSame([], array_values(array_diff($blank, $others)), 'Close the icon with -}} or put the word right behind it');
    }

    public function testTheDictionaryListsEveryIconOnce(): void
    {
        $document = (string) file_get_contents(__DIR__ . '/../docs/design-system/icons.md');
        preg_match_all('/^\| `([a-z]+)` \|/m', (string) strstr($document, '## The dictionary'), $rows);

        self::assertEqualsCanonicalizing(array_keys(OwnIcons::DRAWINGS), $rows[1]);
    }

    /**
     * @return list<string>
     */
    private function iconNames(string $template): array
    {
        preg_match_all(self::FIRST_ARGUMENT, $template, $calls);
        $names = [];

        foreach ($calls[1] as $argument) {
            // The whole argument, or what follows `?`, `:` or `??` - never the string a condition compares with
            preg_match_all('~(?:^|[?:])\s*([\'"])([^\'"]*)\1~', $argument, $literals);
            array_push($names, ...$literals[2]);
        }

        return $names;
    }
}
