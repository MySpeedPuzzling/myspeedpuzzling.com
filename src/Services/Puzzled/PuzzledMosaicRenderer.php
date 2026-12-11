<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickException;
use ImagickPixel;
use SpeedPuzzling\Web\Value\Puzzled\MosaicOrder;

/**
 * The colour slide's picture (docs/features/puzzled-2026.md "The colour slide"): every puzzle of a player's year as a
 * small square tile, sorted by colour into a 2D gradient (MosaicOrder - the hue flows left to right column by column,
 * light to dark down each column: assign()), the whole grid clipped by the smooth outline of ONE big jigsaw piece
 * (JigsawGeometry::piece(), tabs top and right like the prototype's `#pc`) with a faint light edge, thin dark gaps
 * between the tiles. A transparent WebP, SIZE × SIZE.
 *
 * The tile size follows the count, so the piece is always full and no cover is repeated: layout() lays a grid of
 * (nearly) square cells whose lines fall on the piece body's four straight edges (the body is a whole number of cells
 * wide and tall) and picks the one with exactly as many cells at least INSIDE in the piece as there are covers, or the
 * fewest more; the few left over (the least inside) and the slivers the outline only cuts into are flat tiles of their
 * neighbour's colour. A cover that cannot be read is a tile of its colour.
 *
 * Pure: the tiles' bytes in, the image out - what to show (privacy, sampling) is decided before (PuzzledMosaic).
 */
readonly final class PuzzledMosaicRenderer
{
    /** Bump with every change of the drawing: the mosaic's URL carries it (PuzzledMosaic::versionOf()) */
    public const int VERSION = 3;

    public const int SIZE = 1200;

    /** Room around the piece, so its antialiased edge and its outline are never cut */
    private const int MARGIN = 12;

    /** The piece mask's resolution (px of SIZE per mask px) */
    private const int MASK_STEP = 3;

    /** A cell holds a cover when at least this share of it is inside the piece (the outline cuts the rest away) */
    private const float INSIDE = 0.2;

    /** How far from square a cell may be (rows vs columns of the body), so the count can be met closely - a year of
     * a few covers may have tall or wide ones (2 covers = two halves, never 2 covers and 2 flat tiles) */
    private const float ASPECT_SLACK = 0.15;

    private const float FEW_ASPECT_SLACK = 0.5;

    private const int FEW = 12;

    /** The gap between tiles, as a share of the cell (Jan's reference: ~2 px at 1080 wide, never above ~6 % of a tile) */
    private const float GAP_SHARE = 0.06;

    private const int GAP_MAX = 3;

    /** The piece behind the tiles - what the gaps show */
    private const string GROUND = '#0d0f17';

    /** The piece's faint light edge */
    private const string OUTLINE = 'rgba(255, 255, 255, 0.32)';

    private const float OUTLINE_WIDTH = 2.5;

    /** How far a flat tile at the edge leans to the ground: it reads as the piece's rim, never as a missing picture */
    private const float EDGE_SHADE = 0.35;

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
        $gap = self::gapOf(min($layout['width'], $layout['height']));
        $nominal = max(1, (int) ceil(max($layout['width'], $layout['height'])) - $gap + 1);

        // Decode each cover into its tile at once (a few hundred small images, never a few hundred full ones)
        $prepared = [];

        foreach ($tiles as $tile) {
            $image = $this->tileImage($tile['bytes'], $nominal);
            $hex = $tile['hex'] ?? ($image !== null ? self::colourOf($image) : null);
            $prepared[] = ['image' => $image, 'hex' => $hex];
        }

        $assigned = self::assign($layout['cells'], MosaicOrder::sort($prepared, static fn (array $tile): null|string => $tile['hex']));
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
        $flat = new ImagickDraw();
        // ImageMagick refuses to draw an empty ImagickDraw ("Unable to draw image") - a count whose layout has no
        // leftovers and no slivers (11 covers) with every cover readable has no flat tile at all
        $flatTiles = 0;
        $hexByCell = [];

        foreach ($assigned as [$cell, $tile]) {
            [$x, $y, $width, $height] = self::rectangle($layout, $gap, $cell['column'], $cell['row']);
            $hexByCell[$cell['column']][$cell['row']] = $tile['hex'] ?? self::NO_COLOUR;

            if ($tile['image'] === null) {
                $flat->setFillColor(new ImagickPixel($tile['hex'] ?? self::NO_COLOUR));
                $flat->rectangle($x, $y, $x + $width - 1, $y + $height - 1);
                $flatTiles++;

                continue;
            }

            $image = $tile['image'];

            if ($image->getImageWidth() !== $width || $image->getImageHeight() !== $height) {
                $image->cropImage($width, $height, intdiv(max(0, $image->getImageWidth() - $width), 2), intdiv(max(0, $image->getImageHeight() - $height), 2));
                $image->setImagePage(0, 0, 0, 0);
            }

            $layer->compositeImage($image, Imagick::COMPOSITE_OVER, $x, $y);
            $image->clear();
        }

        // The cells left over and the slivers the outline cuts into: their nearest neighbour's colour, so the silhouette
        // is whole
        foreach ($layout['edges'] as $cell) {
            [$x, $y, $width, $height] = self::rectangle($layout, $gap, $cell['column'], $cell['row']);
            $flat->setFillColor(new ImagickPixel(self::shaded(self::neighbourOf($hexByCell, $cell['column'], $cell['row']))));
            $flat->rectangle($x, $y, $x + $width - 1, $y + $height - 1);
            $flatTiles++;
        }

        if ($flatTiles > 0) {
            $layer->drawImage($flat);
        }

        // The piece's own smooth edge cuts the grid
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

        $outline = new ImagickDraw();
        $outline->setFillOpacity(0);
        $outline->setStrokeColor(new ImagickPixel(self::OUTLINE));
        $outline->setStrokeWidth(self::OUTLINE_WIDTH);
        $outline->setStrokeAntialias(true);
        $outline->polygon($piece);
        $canvas->drawImage($outline);

        $canvas->setImageFormat('webp');
        $canvas->setImageCompressionQuality(88);
        $canvas->setOption('webp:method', '4');
        $canvas->stripImage();
        $bytes = $canvas->getImageBlob();
        $canvas->clear();

        return $bytes;
    }

    /**
     * The grid for $count tiles (SIZE px): cell width and height, the grid's anchor (the body's top left corner), the
     * $count cells most inside the piece, column by column from the left, each top to bottom (assign() fills them), and
     * the cells left over plus the slivers the outline only cuts into (`edges`).
     *
     * @return array{width: float, height: float, originX: float, originY: float, cells: list<array{column: int, row: int}>, edges: list<array{column: int, row: int}>}
     */
    public function layout(int $count): array
    {
        [$side, $originX, $originY] = $this->pieceBox();
        $layout = ['width' => $side, 'height' => $side, 'originX' => $originX, 'originY' => $originY, 'cells' => [], 'edges' => []];

        if ($count < 1) {
            return $layout;
        }

        $coverage = $this->coverage();
        $area = $coverage['sums'][$coverage['height']][$coverage['width']] * self::MASK_STEP ** 2;
        $best = null;

        // The body columns × rows whose cells inside the piece hold every cover with the least flat area left (the
        // cells least inside that give their place up, and the slivers along the curves)
        for ($columns = 1; $columns <= 120; $columns++) {
            $slack = $count <= self::FEW ? self::FEW_ASPECT_SLACK : self::ASPECT_SLACK;
            $fewestRows = max(1, (int) ceil($columns * (1 - $slack)));
            $mostRows = max($fewestRows, (int) floor($columns * (1 + $slack)));

            for ($rows = $fewestRows; $rows <= $mostRows; $rows++) {
                $estimate = $area / (($side / $columns) * ($side / $rows));

                if ($estimate < $count * 0.7 || $estimate > $count * 1.5 + 8) {
                    continue;
                }

                $grid = $this->grid($coverage, $originX, $originY, $side / $columns, $side / $rows);
                $excess = count($grid['cells']) - $count;

                if ($excess < 0) {
                    continue;
                }

                $inside = array_column($grid['cells'], 'coverage');
                sort($inside);
                $flat = (array_sum(array_slice($inside, 0, $excess)) + $grid['sliverArea']) * ($side / $columns) * ($side / $rows);
                $rank = [round($flat / 100), abs($columns - $rows)];

                if ($best === null || $rank < $best['rank']) {
                    $best = ['rank' => $rank, 'width' => $side / $columns, 'height' => $side / $rows, 'grid' => $grid];
                }
            }
        }

        if ($best === null) {
            return $layout;
        }

        // The cells least inside give their place up: flat tiles like the slivers
        $cells = $best['grid']['cells'];
        usort($cells, static fn (array $a, array $b): int => [$b['coverage'], $a['column'], $a['row']] <=> [$a['coverage'], $b['column'], $b['row']]);
        $kept = array_slice($cells, 0, $count);
        usort($kept, static fn (array $a, array $b): int => [$a['column'], $a['row']] <=> [$b['column'], $b['row']]);
        $strip = static fn (array $cell): array => ['column' => $cell['column'], 'row' => $cell['row']];

        return [
            ...$layout,
            'width' => $best['width'],
            'height' => $best['height'],
            'cells' => array_map($strip, $kept),
            'edges' => array_map($strip, [...array_slice($cells, $count), ...$best['grid']['edges']]),
        ];
    }

    public static function gapOf(float $size): int
    {
        return (int) max(1, min(self::GAP_MAX, round($size * self::GAP_SHARE)));
    }

    /**
     * The colour-sorted tiles into the cells: column by column, left to right, each column the next tiles of the hue
     * order - and within a column the lightest on top, so the rainbow runs across and light to dark runs down
     *
     * @param list<array{column: int, row: int}> $cells by column, then top to bottom
     * @param list<array{image: null|Imagick, hex: null|string}> $tiles in colour order (MosaicOrder::sort())
     * @return list<array{array{column: int, row: int}, array{image: null|Imagick, hex: null|string}}>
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
     * The grid's cells at least INSIDE in the piece (with how much), and the slivers the piece only touches
     *
     * @param array{width: int, height: int, sums: list<list<int>>} $coverage
     * @return array{cells: list<array{column: int, row: int, coverage: float}>, edges: list<array{column: int, row: int}>, sliverArea: float}
     */
    private function grid(array $coverage, float $originX, float $originY, float $width, float $height): array
    {
        $cells = [];
        $edges = [];
        $sliverArea = 0.0;
        $firstColumn = (int) floor(-$originX / $width);
        $lastColumn = (int) ceil((self::SIZE - $originX) / $width);
        $firstRow = (int) floor(-$originY / $height);
        $lastRow = (int) ceil((self::SIZE - $originY) / $height);

        for ($column = $firstColumn; $column < $lastColumn; $column++) {
            for ($row = $firstRow; $row < $lastRow; $row++) {
                $inside = self::covered($coverage, $originX + $column * $width, $originY + $row * $height, $width, $height);

                if ($inside >= self::INSIDE) {
                    $cells[] = ['column' => $column, 'row' => $row, 'coverage' => $inside];
                } elseif ($inside > 0.01) {
                    $edges[] = ['column' => $column, 'row' => $row];
                    $sliverArea += $inside;
                }
            }
        }

        return ['cells' => $cells, 'edges' => $edges, 'sliverArea' => $sliverArea];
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
        $area = ($width / self::MASK_STEP) * ($height / self::MASK_STEP);

        if ($area <= 0 || $right <= $left || $bottom <= $top) {
            return 0.0;
        }

        $sums = $coverage['sums'];

        return ($sums[$bottom][$right] - $sums[$top][$right] - $sums[$bottom][$left] + $sums[$top][$left]) / $area;
    }

    /**
     * A cell's tile in whole pixels: from the grid line + half the gap to the next grid line - the other half, so every
     * gap is exactly $gap px (tiles differ by at most a pixel)
     *
     * @param array{width: float, height: float, originX: float, originY: float, cells: list<array{column: int, row: int}>, edges: list<array{column: int, row: int}>} $layout
     * @return array{int, int, int, int} x, y, width, height
     */
    private static function rectangle(array $layout, int $gap, int $column, int $row): array
    {
        $before = intdiv($gap, 2);
        $after = $gap - $before;
        $left = (int) round($layout['originX'] + $column * $layout['width']) + $before;
        $right = (int) round($layout['originX'] + ($column + 1) * $layout['width']) - $after;
        $top = (int) round($layout['originY'] + $row * $layout['height']) + $before;
        $bottom = (int) round($layout['originY'] + ($row + 1) * $layout['height']) - $after;

        return [$left, $top, max(1, $right - $left), max(1, $bottom - $top)];
    }

    /**
     * The colour of the nearest drawn tile: in the same column first (the light-to-dark run goes on), then the row
     *
     * @param array<int, array<int, string>> $hexByCell
     */
    private static function neighbourOf(array $hexByCell, int $column, int $row): string
    {
        for ($distance = 1; $distance < 64; $distance++) {
            foreach ([[$column, $row - $distance], [$column, $row + $distance], [$column - $distance, $row], [$column + $distance, $row]] as [$c, $r]) {
                if (isset($hexByCell[$c][$r])) {
                    return $hexByCell[$c][$r];
                }
            }
        }

        return self::NO_COLOUR;
    }

    private static function shaded(string $hex): string
    {
        $mix = static fn (int $from, int $to): int => (int) round($from + (($to - $from) * self::EDGE_SHADE));
        $colour = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
        $ground = sscanf(ltrim(self::GROUND, '#'), '%02x%02x%02x');

        if (!is_array($colour) || !is_array($ground)) {
            return $hex;
        }

        return sprintf('#%02x%02x%02x', $mix((int) $colour[0], (int) $ground[0]), $mix((int) $colour[1], (int) $ground[1]), $mix((int) $colour[2], (int) $ground[2]));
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

    private function tileImage(null|string $bytes, int $side): null|Imagick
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

            // The middle square, then a plain box scale - half the time of cropThumbnailImage()'s filter, and a few
            // hundred covers make up most of the drawing's time
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $square = min($width, $height);
            $image->cropImage($square, $square, intdiv($width - $square, 2), intdiv($height - $square, 2));
            $image->setImagePage(0, 0, 0, 0);
            $image->scaleImage($side, $side);

            // A transparent cover sits on the ground's colour (flattening only then - it is the slow part)
            if ($image->getImageAlphaChannel()) {
                $image->setImageBackgroundColor(new ImagickPixel(self::GROUND));
                $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            }

            return $image;
        } catch (ImagickException) {
            return null;
        }
    }

    /**
     * The dominant colour of a cover without a `colors` analysis, read off its tile's pixels (MosaicOrder::dominant())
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

        return MosaicOrder::dominant($pixels);
    }
}
