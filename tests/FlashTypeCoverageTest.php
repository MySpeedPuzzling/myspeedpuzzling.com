<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A flash of a type nobody renders is a message nobody reads: "player not found" was added as 'primary' and a refused
 * merge as 'error', and neither was ever shown. A type written as a plain string where the flash is added is one that
 * base.html.twig shows, or a named flash another page reads on purpose. A type chosen at runtime (a variable, a ternary,
 * a match, a constant) is not covered here.
 */
final class FlashTypeCoverageTest extends TestCase
{
    /** Read by their name, never shown as a message */
    private const array NAMED = ['pat_created'];

    public function testAFlashWrittenWithALiteralTypeIsShown(): void
    {
        $layout = (string) file_get_contents(__DIR__ . '/../templates/base.html.twig');
        self::assertSame(1, preg_match('/for label in [^\[%]*\[([^\]]+)\]/', $layout, $list), 'The types base.html.twig shows are not where this test reads them.');
        preg_match_all("/'([^']+)'/", $list[1], $shown);

        $calls = 0;
        $unseen = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../src')->name('*.php')->sortByName() as $file) {
            preg_match_all("/(?:addFlash|getFlashBag\(\)->add)\(\s*'([^']+)'\s*,/", $file->getContents(), $types);
            $calls += count($types[1]);

            foreach (array_diff($types[1], $shown[1], self::NAMED) as $type) {
                $unseen[] = $file->getRelativePathname() . ': ' . $type;
            }
        }

        self::assertGreaterThan(0, $calls, 'No flash found - does this test still read them?');
        self::assertSame([], $unseen, 'No page shows a flash of these types - use one of: ' . implode(', ', $shown[1]));
    }
}
