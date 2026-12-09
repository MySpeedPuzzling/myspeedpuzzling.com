<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickException;
use ImagickPixel;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;

/**
 * The colour slide's picture (docs/features/puzzled-2026.md "Colours"): every puzzle of a player's year as a small
 * square-ish tile, sorted by colour (MosaicOrder - the hue flows left to right column by column, light to dark down
 * each column: assign()), packed into the
 * silhouette of ONE big jigsaw piece (JigsawGeometry::piece(), tabs top and right like the prototype's `#pc`), thin
 * dark gaps between the tiles. A transparent WebP, SIZE × SIZE.
 *
 * The tile size follows the count, so the piece is always full and no cover is repeated: layout() finds the tile
 * width and height whose cells inside the piece are exactly the count (a cell is inside when at least INSIDE of it is);
 * when no size hits it, the few cells least inside are left empty. A cover that cannot be read is a tile of its colour.
 *
 * Pure: the tiles' bytes in, the image out - what to show (privacy, sampling) is decided before (PuzzledMosaic).
 */
readonly final class PuzzledMosaicRenderer
{
    /** Bump with every change of the drawing: the mosaic's URL carries it (PuzzledMosaic::versionOf()) */
    public const int VERSION = 1;

    public const int SIZE = 1200;

    /** Room around the piece, so its antialiased edge is never cut */
    private const int MARGIN = 12;

    /** The coverage grid's resolution (px of SIZE per mask px) */
    private const int MASK_STEP = 3;

    /** A cell is in the piece when at least this share of it is - the tiles at the edge are cut along the curve, so
     * the silhouette is full (at a half, the tabs showed the ground between their few tiles) */
    private const float INSIDE = 0.3;

    /** Tile proportions tried, closest to square first */
    private const array ASPECTS = [1.0, 0.96, 1.04, 0.92, 1.08, 0.88, 1.12, 0.85, 1.15];

    /** The piece behind the tiles - what the gaps show */
    private const string GROUND = '#0d0f17';

    /** A tile without a picture and without a known colour */
    private const string NO_COLOUR = '#3a3f55';

    public function __construct(
        private JigsawGeometry $jigsawGeometry,
    ) {
    }

    /**
     * @param list<array{bytes: null|string, hex: null|string}> $tiles
     */
    public function draw(array $tiles): string
    {
        $layout = $this->layout(count($tiles));
        $tileWidth = $layout['tileWidth'];
        $tileHeight = $layout['tileHeight'];
        $gap = (int) max(1, min(8, round(min($tileWidth, $tileHeight) * 0.07)));
        $innerWidth = max(1, (int) round($tileWidth) - $gap);
        $innerHeight = max(1, (int) round($tileHeight) - $gap);
        $radius = min($innerWidth, $innerHeight) >= 24 ? (int) round(min($innerWidth, $innerHeight) * 0.1) : 0;

        // Decode each cover into its tile at once (a few hundred small images, never a few hundred full ones)
        $prepared = [];

        foreach ($tiles as $tile) {
            $image = $this->tileImage($tile['bytes'], $innerWidth, $innerHeight);
            $hex = $tile['hex'] ?? ($image !== null ? self::colourOf($image) : null);
            $prepared[] = ['image' => $image, 'hex' => $hex];
        }

        $prepared = MosaicOrder::sort($prepared, static fn (array $tile): null|string => $tile['hex']);

        $piece = $this->piecePoints();
        $canvas = new Imagick();
        $canvas->newImage(self::SIZE, self::SIZE, new ImagickPixel('transparent'));
        $canvas->setImageFormat('png');

        $ground = new ImagickDraw();
        $ground->setFillColor(new ImagickPixel(self::GROUND));
        $ground->polygon($piece);
        $canvas->drawImage($ground);

        $layer = new Imagick();
        $layer->newImage(self::SIZE, self::SIZE, new ImagickPixel('transparent'));
        $layer->setImageFormat('png');
        $roundMask = $radius > 0 ? self::roundMask($innerWidth, $innerHeight, $radius) : null;

        foreach (self::assign($layout['cells'], $prepared) as [$cell, $tile]) {
            $image = $tile['image'] ?? self::filled($innerWidth, $innerHeight, $tile['hex'] ?? self::NO_COLOUR);
            $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);

            if ($roundMask !== null) {
                $image->compositeImage($roundMask, Imagick::COMPOSITE_DSTIN, 0, 0);
            }

            $layer->compositeImage($image, Imagick::COMPOSITE_OVER, (int) round($cell['x'] + $gap / 2), (int) round($cell['y'] + $gap / 2));
            $image->clear();
        }

        $roundMask?->clear();

        // The piece's own edge: the tiles at its border are cut along the curve
        $mask = new Imagick();
        $mask->newImage(self::SIZE, self::SIZE, new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->polygon($piece);
        $mask->drawImage($draw);
        $layer->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
        $mask->clear();

        $canvas->compositeImage($layer, Imagick::COMPOSITE_OVER, 0, 0);
        $layer->clear();

        $canvas->setImageFormat('webp');
        $canvas->setImageCompressionQuality(82);
        $canvas->setOption('webp:method', '4');
        $canvas->stripImage();
        $bytes = $canvas->getImageBlob();
        $canvas->clear();

        return $bytes;
    }

    /**
     * The cells of $count tiles inside the piece (SIZE px), column by column from the left, each top to bottom
     * (assign() fills them).
     *
     * @return array{tileWidth: float, tileHeight: float, cells: list<array{x: float, y: float, column: int}>}
     */
    public function layout(int $count): array
    {
        if ($count < 1) {
            return ['tileWidth' => 0.0, 'tileHeight' => 0.0, 'cells' => []];
        }

        $coverage = $this->coverage();
        [$originX, $originY] = $this->bodyOrigin();
        $best = null;

        foreach (self::ASPECTS as $aspect) {
            // The widest tile whose cells still hold every cover (more cells the smaller the tile)
            $low = 2.0;
            $high = (float) self::SIZE;

            for ($i = 0; $i < 40; $i++) {
                $middle = ($low + $high) / 2;

                if (count($this->cells($coverage, $originX, $originY, $middle, $middle * $aspect)) >= $count) {
                    $low = $middle;
                } else {
                    $high = $middle;
                }
            }

            $cells = $this->cells($coverage, $originX, $originY, $low, $low * $aspect);
            $excess = count($cells) - $count;

            if ($best === null || $excess < $best['excess']) {
                $best = ['excess' => $excess, 'width' => $low, 'height' => $low * $aspect, 'cells' => $cells];
            }

            if ($excess === 0) {
                break;
            }
        }

        $cells = $best['cells'];

        // Too many cells: the ones least inside the piece stay empty
        if ($best['excess'] > 0) {
            $byCoverage = $cells;
            uasort($byCoverage, static fn (array $a, array $b): int => [$a['coverage'], $a['column'], $a['row']] <=> [$b['coverage'], $b['column'], $b['row']]);

            foreach (array_slice(array_keys($byCoverage), 0, $best['excess']) as $key) {
                unset($cells[$key]);
            }
        }

        $cells = array_values($cells);
        usort($cells, static fn (array $a, array $b): int => [$a['column'], $a['row']] <=> [$b['column'], $b['row']]);

        return [
            'tileWidth' => $best['width'],
            'tileHeight' => $best['height'],
            'cells' => array_map(static fn (array $cell): array => ['x' => $cell['x'], 'y' => $cell['y'], 'column' => $cell['column']], $cells),
        ];
    }

    /**
     * The colour-sorted tiles into the cells: column by column, left to right, each column the next tiles of the hue
     * order - and within a column the lightest on top, so the rainbow runs across and light to dark runs down
     *
     * @param list<array{x: float, y: float, column: int}> $cells by column, then top to bottom
     * @param list<array{image: null|Imagick, hex: null|string}> $tiles in colour order (MosaicOrder::sort())
     * @return list<array{array{x: float, y: float, column: int}, array{image: null|Imagick, hex: null|string}}>
     */
    public static function assign(array $cells, array $tiles): array
    {
        $columns = [];

        foreach ($cells as $cell) {
            $columns[$cell['column']][] = $cell;
        }

        $assigned = [];
        $next = 0;

        foreach ($columns as $column) {
            $chunk = array_slice($tiles, $next, count($column));
            $next += count($chunk);
            usort($chunk, static fn (array $a, array $b): int => MosaicOrder::lightness($b['hex']) <=> MosaicOrder::lightness($a['hex']));

            foreach ($chunk as $index => $tile) {
                $assigned[] = [$column[$index], $tile];
            }
        }

        return $assigned;
    }

    /**
     * The cells of a grid anchored at the piece body's top left corner that are at least INSIDE in the piece
     *
     * @param array{width: int, height: int, sums: list<list<int>>} $coverage
     * @return list<array{x: float, y: float, column: int, row: int, coverage: float}>
     */
    private function cells(array $coverage, float $originX, float $originY, float $width, float $height): array
    {
        $cells = [];
        $firstColumn = (int) floor(-$originX / $width);
        $lastColumn = (int) ceil((self::SIZE - $originX) / $width);
        $firstRow = (int) floor(-$originY / $height);
        $lastRow = (int) ceil((self::SIZE - $originY) / $height);

        for ($column = $firstColumn; $column < $lastColumn; $column++) {
            for ($row = $firstRow; $row < $lastRow; $row++) {
                $x = $originX + $column * $width;
                $y = $originY + $row * $height;
                $inside = self::covered($coverage, $x, $y, $width, $height);

                if ($inside >= self::INSIDE) {
                    $cells[] = ['x' => $x, 'y' => $y, 'column' => $column, 'row' => $row, 'coverage' => $inside];
                }
            }
        }

        return $cells;
    }

    /**
     * The share of a rectangle (SIZE px) inside the piece, from the summed-area table of its mask
     *
     * @param array{width: int, height: int, sums: list<list<int>>} $coverage
     */
    private static function covered(array $coverage, float $x, float $y, float $width, float $height): float
    {
        $left = (int) max(0, min($coverage['width'], round($x / self::MASK_STEP)));
        $right = (int) max(0, min($coverage['width'], round(($x + $width) / self::MASK_STEP)));
        $top = (int) max(0, min($coverage['height'], round($y / self::MASK_STEP)));
        $bottom = (int) max(0, min($coverage['height'], round(($y + $height) / self::MASK_STEP)));
        $area = (($x + $width) / self::MASK_STEP - $x / self::MASK_STEP) * (($y + $height) / self::MASK_STEP - $y / self::MASK_STEP);

        if ($area <= 0 || $right <= $left || $bottom <= $top) {
            return 0.0;
        }

        $sums = $coverage['sums'];
        $inside = $sums[$bottom][$right] - $sums[$top][$right] - $sums[$bottom][$left] + $sums[$top][$left];

        return $inside / $area;
    }

    /**
     * The piece's mask at SIZE / MASK_STEP as a summed-area table: sums[y][x] = mask pixels above and left of (x, y)
     *
     * @return array{width: int, height: int, sums: list<list<int>>}
     */
    private function coverage(): array
    {
        $size = intdiv(self::SIZE, self::MASK_STEP);
        $points = array_map(
            static fn (array $point): array => ['x' => $point['x'] / self::MASK_STEP, 'y' => $point['y'] / self::MASK_STEP],
            $this->piecePoints(),
        );

        $mask = new Imagick();
        $mask->newImage($size, $size, new ImagickPixel('black'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->polygon($points);
        $mask->drawImage($draw);
        /** @var list<int> $pixels */
        $pixels = $mask->exportImagePixels(0, 0, $size, $size, 'R', Imagick::PIXEL_CHAR);
        $mask->clear();

        $sums = [array_fill(0, $size + 1, 0)];

        for ($y = 0; $y < $size; $y++) {
            $row = [0];
            $running = 0;

            for ($x = 0; $x < $size; $x++) {
                $running += $pixels[$y * $size + $x] >= 128 ? 1 : 0;
                $row[] = $sums[$y][$x + 1] + $running;
            }

            $sums[] = $row;
        }

        return ['width' => $size, 'height' => $size, 'sums' => $sums];
    }

    /**
     * The piece's outline as an SVG path in a 0..SIZE box - the story draws it under the picture while it loads, and
     * as the fallback without covers (Twig `puzzled_mosaic_piece_path()`)
     */
    public function piecePath(): string
    {
        [$side, $offsetX, $offsetY] = $this->pieceBox();

        return $this->jigsawGeometry->piece([1, 1, -1, -1], $side, $offsetX, $offsetY);
    }

    /**
     * The piece's outline in SIZE px: the body as large as fits with its tabs, centred
     *
     * @return list<array{x: float, y: float}>
     */
    private function piecePoints(): array
    {
        [$side, $offsetX, $offsetY] = $this->pieceBox();

        return array_map(
            static fn (array $point): array => ['x' => $point[0], 'y' => $point[1]],
            $this->jigsawGeometry->polygon($this->jigsawGeometry->piece([1, 1, -1, -1], $side, $offsetX, $offsetY), 32),
        );
    }

    /**
     * @return array{float, float}
     */
    private function bodyOrigin(): array
    {
        [, $offsetX, $offsetY] = $this->pieceBox();

        return [$offsetX, $offsetY];
    }

    /**
     * The body's side and top left corner: the piece of side 100 measured, then scaled to fit SIZE - 2 × MARGIN
     *
     * @return array{float, float, float}
     */
    private function pieceBox(): array
    {
        $unit = $this->jigsawGeometry->polygon($this->jigsawGeometry->piece([1, 1, -1, -1], 100, 0, 0), 32);
        $xs = [0.0, ...array_column($unit, 0)];
        $ys = [0.0, ...array_column($unit, 1)];
        $width = max($xs) - min($xs);
        $height = max($ys) - min($ys);
        $scale = (self::SIZE - 2 * self::MARGIN) / max($width, $height);
        $offsetX = (self::SIZE - $width * $scale) / 2 - min($xs) * $scale;
        $offsetY = (self::SIZE - $height * $scale) / 2 - min($ys) * $scale;

        return [100 * $scale, $offsetX, $offsetY];
    }

    private function tileImage(null|string $bytes, int $width, int $height): null|Imagick
    {
        if ($bytes === null || $bytes === '') {
            return null;
        }

        try {
            $image = new Imagick();
            $image->readImageBlob($bytes);
            $image->setIteratorIndex(0);

            // A HEIC rendition decodes as YCbCr, a print file as CMYK - composited as they are they turn green and pink
            if ($image->getImageColorspace() !== Imagick::COLORSPACE_SRGB) {
                $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            }

            $image->setImageBackgroundColor(new ImagickPixel(self::GROUND));
            $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $image->cropThumbnailImage($width, $height);
            $image->setImagePage(0, 0, 0, 0);
            $image->setImageFormat('png');

            return $image;
        } catch (ImagickException) {
            return null;
        }
    }

    /**
     * The mean colour of a cover without a `colors` analysis, read off its tile
     */
    private static function colourOf(Imagick $image): null|string
    {
        $small = clone $image;
        $small->scaleImage(12, 12);
        $width = $small->getImageWidth();
        $height = $small->getImageHeight();
        /** @var list<int> $channels */
        $channels = $small->exportImagePixels(0, 0, $width, $height, 'RGB', Imagick::PIXEL_CHAR);
        $small->clear();

        $pixels = [];

        for ($i = 0; $i + 2 < count($channels); $i += 3) {
            $pixels[] = [sprintf('#%02x%02x%02x', $channels[$i], $channels[$i + 1], $channels[$i + 2]), 1.0];
        }

        return MosaicOrder::mean($pixels);
    }

    private static function filled(int $width, int $height, string $hex): Imagick
    {
        $image = new Imagick();
        $image->newImage($width, $height, new ImagickPixel($hex));
        $image->setImageFormat('png');

        return $image;
    }

    private static function roundMask(int $width, int $height, int $radius): Imagick
    {
        $mask = new Imagick();
        $mask->newImage($width, $height, new ImagickPixel('transparent'));
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel('white'));
        $draw->roundRectangle(0, 0, $width - 1, $height - 1, $radius, $radius);
        $mask->drawImage($draw);

        return $mask;
    }
}
