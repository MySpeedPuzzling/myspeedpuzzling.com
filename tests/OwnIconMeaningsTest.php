<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * One icon has one meaning (docs/design-system/icons.md). A meaning that has moved to our own set gets a rule here: the
 * old glyph next to the words of that meaning, so a new page cannot bring it back. The words may stand on the line of
 * the glyph or on the one before or after it.
 *
 * A place that keeps an old glyph is listed with its reason. A listed place that has moved on is no failure - several
 * people work on the pages at once.
 */
final class OwnIconMeaningsTest extends TestCase
{
    private const string ORGANISER = 'organiser page, moves with the organiser and compete pages';

    /**
     * @param array<string, string> $allowed file => why its glyph stays
     */
    #[DataProvider('provideMeanings')]
    public function testAMeaningDoesNotGetItsOldGlyphBack(string $glyph, null|string $words, array $allowed, string $instead, string $old): void
    {
        self::assertNotSame([], self::glyphLines("<p>\n" . $old . "\n</p>", $glyph, $words), 'The rule does not see the markup it is there for');

        $scanned = 0;
        $found = [];

        foreach (self::sources() as $file => $contents) {
            $scanned++;

            if (isset($allowed[$file])) {
                continue;
            }

            foreach (self::glyphLines($contents, $glyph, $words) as $line) {
                $found[] = $file . ':' . $line;
            }
        }

        self::assertGreaterThan(1000, $scanned, 'The scan found almost no files');
        self::assertSame([], $found, 'Use ' . $instead . ' - docs/design-system/icons.md');
    }

    /**
     * @return iterable<string, array{glyph: string, words: null|string, allowed: array<string, string>, instead: string, old: string}>
     */
    public static function provideMeanings(): iterable
    {
        yield 'Unboxed is the crossed picture, not a crossed eye (hidden) and not a box (your copy)' => [
            'glyph' => '~\bbi-(?:eye-slash|box(?:-seam)?)(?![-\w])|\'(?:eye-slash|box-seam)\'~',
            'words' => '~unboxed~i',
            'allowed' => [
                'templates/event_manage/_round_puzzle.html.twig' => self::ORGANISER,
                'templates/event_wizard/_review_rounds.html.twig' => self::ORGANISER,
                'templates/event_wizard/puzzles.html.twig' => self::ORGANISER,
                'templates/methodology/index.html.twig' => 'how much a puzzle needs its box, a trait of the puzzle',
            ],
            'instead' => "own_icon('unboxed')",
            'old' => '<i class="bi bi-eye-slash"></i> {{ \'unboxed\'|trans }}',
        ];
    }

    /**
     * @return list<int>
     */
    private static function glyphLines(string $contents, string $glyph, null|string $words): array
    {
        if (preg_match($glyph, $contents) !== 1) {
            return [];
        }

        $lines = explode("\n", $contents);
        $found = [];

        foreach ($lines as $index => $line) {
            if (preg_match($glyph, $line) !== 1) {
                continue;
            }

            if ($words === null || preg_match($words, implode("\n", array_slice($lines, max(0, $index - 1), $index === 0 ? 2 : 3))) === 1) {
                $found[] = $index + 1;
            }
        }

        return $found;
    }

    /**
     * Templates, scripts and the PHP that names an icon - not the icon font's own style sheets.
     *
     * @return iterable<string, string>
     */
    private static function sources(): iterable
    {
        $root = dirname(__DIR__);
        $files = new Finder()->files()->in([$root . '/templates', $root . '/assets', $root . '/src'])->name(['*.twig', '*.js', '*.php'])->notPath('icons/');

        foreach ($files as $file) {
            yield substr($file->getPathname(), strlen($root) + 1) => $file->getContents();
        }
    }
}
