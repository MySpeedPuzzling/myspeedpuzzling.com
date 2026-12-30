<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ChartColour;
use Symfony\Component\Finder\Finder;

/**
 * A chart gets a name instead of a colour, and assets/chart_colours.js looks it up in the page. A name that the stylesheet
 * does not know would be drawn without any colour, and nothing would say so.
 */
final class ChartColourTest extends TestCase
{
    public function testTheStylesheetKnowsEveryNameTheServerAndTheScriptsUse(): void
    {
        $root = dirname(__DIR__, 2);
        preg_match_all('~^    --chart-([a-z0-9-]+): #\{\$chart-\1\};$~m', (string) file_get_contents($root . '/assets/styles/_chart-colours.scss'), $known);
        self::assertGreaterThan(10, count($known[1]));

        // Only the purple dark look has these; every other look takes the colour behind the comma
        preg_match_all('~^        --chart-([a-z0-9-]+): ~m', (string) file_get_contents($root . '/assets/styles/dark.scss'), $onlyPurple);
        self::assertNotSame([], $onlyPurple[1]);
        self::assertSame([], array_intersect($onlyPurple[1], $known[1]));

        foreach ([...array_column(ChartColour::cases(), 'value'), ChartColour::ownArea(0.18)] as $colour) {
            self::assertSame(1, preg_match('~^var\(--chart-([a-z0-9-]+)(, rgba\([0-9., ]+\))?\)$~', $colour, $name), $colour);
            self::assertContains($name[1], isset($name[2]) ? $onlyPurple[1] : $known[1], $colour);
        }

        foreach (['assets/chart_colours.js', 'assets/controllers/statistics_activity_controller.js'] as $script) {
            preg_match_all("~chartColour\('([^']+)'\)~", (string) file_get_contents($root . '/' . $script), $used);
            self::assertNotSame([], $used[1], $script);
            self::assertSame([], array_diff($used[1], $known[1], $onlyPurple[1]), $script);
        }
    }

    /** The site's coral typed into a chart stays coral on the purple dark look. The pictures drawn on the server keep theirs */
    public function testNoChartTypesTheCoralItself(): void
    {
        $files = (new Finder())->files()->in(dirname(__DIR__, 2) . '/src')->name('*.php')->contains('ChartBuilderInterface');
        self::assertGreaterThan(8, count($files));

        foreach ($files as $file) {
            self::assertSame(0, preg_match('~232, ?72, ?75|254, ?64, ?66|254, ?105, ?106|#(?:fe696a|e8484b)~i', $file->getContents()), $file->getRelativePathname() . ': take a name of ChartColour');
        }
    }

    /**
     * Custom properties stay out of app.css until after 28 February 2027: the pages of online events use the same file. The
     * charts' names are the one exception, because nothing but the chart script reads them.
     */
    public function testOnlyTheChartScriptReadsTheNames(): void
    {
        $root = dirname(__DIR__, 2);
        $files = (new Finder())->files()->in([$root . '/assets/styles', $root . '/assets/controllers', $root . '/templates'])->name(['*.scss', '*.css', '*.js', '*.twig']);
        $readers = [];

        foreach ($files as $file) {
            if (preg_match('~var\(\s*--chart-~', (string) preg_replace('~^\s*//.*$~m', '', $file->getContents())) === 1) {
                $readers[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $readers, 'In a stylesheet write $chart-…, in a template a class');
    }
}
