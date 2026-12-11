<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Imagick;
use ImagickPixel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaicRenderer;

/**
 * The colour mosaic (docs/features/puzzled-2026.md "The colour slide"): a square grid clipped by one big piece - the
 * cell size follows the count, so a cover is never repeated and the piece is full; the hue runs across, lightness down.
 */
final class PuzzledMosaicRendererTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function counts(): iterable
    {
        foreach ([1, 2, 5, 12, 37, 78, 150, 333, 600] as $count) {
            yield $count . ' covers' => [$count];
        }
    }

    #[DataProvider('counts')]
    public function testEveryCoverHasItsOwnCellInsideThePiece(int $count): void
    {
        $layout = (new PuzzledMosaicRenderer(new JigsawGeometry()))->layout($count);

        self::assertCount($count, $layout['cells']);

        $positions = array_map(static fn (array $cell): string => $cell['column'] . ':' . $cell['row'], [...$layout['cells'], ...$layout['edges']]);
        self::assertSame($positions, array_values(array_unique($positions)), 'two tiles in one cell');

        foreach ($layout['cells'] as $cell) {
            self::assertGreaterThan(-$layout['width'], $layout['originX'] + $cell['column'] * $layout['width']);
            self::assertLessThan(PuzzledMosaicRenderer::SIZE, $layout['originX'] + $cell['column'] * $layout['width']);
            self::assertGreaterThan(-$layout['height'], $layout['originY'] + $cell['row'] * $layout['height']);
            self::assertLessThan(PuzzledMosaicRenderer::SIZE, $layout['originY'] + $cell['row'] * $layout['height']);
        }

        // (Nearly) square cells - a year of a few covers may have tall or wide ones - never smaller than a thumbnail
        self::assertEqualsWithDelta(1.0, $layout['width'] / $layout['height'], $count <= 12 ? 1.0 : 0.2);
        self::assertGreaterThanOrEqual(36, min($layout['width'], $layout['height']));
    }

    public function testFewerCoversAreBiggerTiles(): void
    {
        $renderer = new PuzzledMosaicRenderer(new JigsawGeometry());

        self::assertGreaterThan($renderer->layout(100)['width'], $renderer->layout(20)['width']);
    }

    public function testGapsAreThinAndFollowTheTile(): void
    {
        self::assertSame(1, PuzzledMosaicRenderer::gapOf(12.0));
        self::assertSame(2, PuzzledMosaicRenderer::gapOf(36.0));
        self::assertSame(3, PuzzledMosaicRenderer::gapOf(200.0));
    }

    public function testColumnsTakeTheHueOrderAndRunLightToDark(): void
    {
        $cells = [
            ['column' => 0, 'row' => 0],
            ['column' => 0, 'row' => 1],
            ['column' => 1, 'row' => 0],
            ['column' => 1, 'row' => 1],
        ];
        $tiles = [
            ['image' => null, 'hex' => '#550000'],
            ['image' => null, 'hex' => '#ff8888'],
            ['image' => null, 'hex' => '#000055'],
            ['image' => null, 'hex' => '#8888ff'],
        ];

        $assigned = array_map(static fn (array $pair): string => $pair[0]['column'] . '@' . $pair[0]['row'] . '=' . $pair[1]['hex'], PuzzledMosaicRenderer::assign($cells, $tiles));

        self::assertSame(['0@0=#ff8888', '0@1=#550000', '1@0=#8888ff', '1@1=#000055'], $assigned);
    }

    public function testItDrawsATransparentWebpWithAColourTileForAnUnreadableCover(): void
    {
        $cover = new Imagick();
        $cover->newImage(60, 40, new ImagickPixel('#3e7bf6'));
        $cover->setImageFormat('png');

        $bytes = (new PuzzledMosaicRenderer(new JigsawGeometry()))->draw([
            ['bytes' => $cover->getImageBlob(), 'hex' => null],
            ['bytes' => 'not a picture', 'hex' => '#e5484d'],
            ['bytes' => null, 'hex' => '#30a46c'],
        ]);

        $image = new Imagick();
        $image->readImageBlob($bytes);
        self::assertSame('WEBP', $image->getImageFormat());
        self::assertSame(PuzzledMosaicRenderer::SIZE, $image->getImageWidth());
        self::assertSame(PuzzledMosaicRenderer::SIZE, $image->getImageHeight());
        // Outside the piece: transparent
        self::assertLessThan(0.05, $image->getImagePixelColor(2, 2)->getColorValue(Imagick::COLOR_ALPHA));
    }

    /**
     * 11 covers fill the piece without a leftover or a sliver: with every cover readable nothing is drawn flat, and an
     * empty ImagickDraw must never reach Imagick::drawImage() ("Unable to draw image")
     */
    public function testEveryCoverReadableWithoutAnyFlatTileDraws(): void
    {
        $renderer = new PuzzledMosaicRenderer(new JigsawGeometry());
        self::assertSame([], $renderer->layout(11)['edges']);

        $tiles = [];

        foreach (range(0, 10) as $index) {
            $cover = new Imagick();
            $cover->newImage(40, 40, new ImagickPixel(sprintf('#%02x7bf6', $index * 20)));
            $cover->setImageFormat('png');
            $tiles[] = ['bytes' => $cover->getImageBlob(), 'hex' => null];
        }

        $image = new Imagick();
        $image->readImageBlob($renderer->draw($tiles));
        self::assertSame('WEBP', $image->getImageFormat());
    }

    /**
     * A print file (CMYK) or a HEIC rendition (YCbCr) is turned into sRGB first - pasted as it is, orange turns blue
     */
    public function testACoverInAnotherColourspaceKeepsItsColours(): void
    {
        $cover = new Imagick();
        $cover->newImage(60, 60, new ImagickPixel('#f76b15'));
        $cover->transformImageColorspace(Imagick::COLORSPACE_CMYK);
        $cover->setImageFormat('jpeg');

        $renderer = new PuzzledMosaicRenderer(new JigsawGeometry());
        $layout = $renderer->layout(1);
        $cell = $layout['cells'][0];

        $image = new Imagick();
        $image->readImageBlob($renderer->draw([['bytes' => $cover->getImageBlob(), 'hex' => null]]));
        $pixel = $image->getImagePixelColor((int) ($layout['originX'] + ($cell['column'] + 0.5) * $layout['width']), (int) ($layout['originY'] + ($cell['row'] + 0.5) * $layout['height']));

        self::assertGreaterThan(0.8, $pixel->getColorValue(Imagick::COLOR_RED));
        self::assertLessThan(0.3, $pixel->getColorValue(Imagick::COLOR_BLUE));
    }
}
