<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\Puzzled;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;

/**
 * The colour mosaic's order (docs/features/puzzled-2026.md "Colours"): a rainbow of the colourful covers, then the
 * greys light to dark, then covers of unknown colour; sampled evenly when a year has more than the mosaic draws.
 */
final class MosaicOrderTest extends TestCase
{
    public function testColoursFlowLikeARainbowThenGreysThenUnknown(): void
    {
        $shuffled = ['#333333', null, '#3e7bf6', '#ffc53d', '#f2f2f2', '#e93d82', '#30a46c', '#e5484d', '#8e4ec6', '#f76b15', '#12a594'];

        self::assertSame(
            ['#e5484d', '#f76b15', '#ffc53d', '#30a46c', '#12a594', '#3e7bf6', '#8e4ec6', '#e93d82', '#f2f2f2', '#333333', null],
            MosaicOrder::sort($shuffled, static fn (null|string $hex): null|string => $hex),
        );
    }

    public function testTheSameColourKeepsItsOrder(): void
    {
        $items = [['a', '#3e7bf6'], ['b', '#3e7bf6'], ['c', '#3e7bf6']];

        self::assertSame($items, MosaicOrder::sort($items, static fn (array $item): string => $item[1]));
    }

    public function testSamplingIsEvenAndKeepsTheOrder(): void
    {
        self::assertSame([0, 1, 2], MosaicOrder::sample([0, 1, 2], 5));
        self::assertSame([0, 2, 5, 7], MosaicOrder::sample(range(0, 9), 4));
        self::assertCount(MosaicOrder::MAX_TILES, MosaicOrder::sample(range(1, 1000), MosaicOrder::MAX_TILES));
    }

    public function testTheMeanIsWeightedInLinearLight(): void
    {
        self::assertSame('#808080', MosaicOrder::mean([['#808080', 1.0]]));
        // Black and white half and half is a light grey in linear light (not #808080)
        self::assertSame('#bcbcbc', MosaicOrder::mean([['#000000', 0.5], ['#ffffff', 0.5]]));
        self::assertSame('#ff0000', MosaicOrder::mean([['#ff0000', 0.7], ['nonsense', 0.3]]));
        self::assertNull(MosaicOrder::mean([]));
        self::assertNull(MosaicOrder::mean([['#ff0000', 0.0]]));
    }

    public function testTheDominantColourIsTheMostProminentSaturatedHue(): void
    {
        // A cover mostly white with a red third is a red one, not a pink-grey mean
        self::assertSame('#cc2222', MosaicOrder::dominant([['#f4f4f4', 0.6], ['#cc2222', 0.3], ['#222222', 0.1]]));
        // Two blues in one hue bucket are their mean, the small orange accent loses
        $blue = MosaicOrder::dominant([['#2255cc', 0.4], ['#3366dd', 0.4], ['#ff8800', 0.2]]);
        self::assertSame(MosaicOrder::mean([['#2255cc', 0.4], ['#3366dd', 0.4]]), $blue);
        // Hardly any colour: a grey cover, its mean
        self::assertSame(MosaicOrder::mean([['#f0f0f0', 0.95], ['#ff0000', 0.05]]), MosaicOrder::dominant([['#f0f0f0', 0.95], ['#ff0000', 0.05]]));
        self::assertNull(MosaicOrder::dominant([]));
    }

    public function testLightness(): void
    {
        self::assertGreaterThan(MosaicOrder::lightness('#333333'), MosaicOrder::lightness('#f2f2f2'));
        self::assertSame(0.5, MosaicOrder::lightness(null));
    }
}
