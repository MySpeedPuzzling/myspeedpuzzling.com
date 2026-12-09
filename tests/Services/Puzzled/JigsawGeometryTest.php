<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;

/**
 * The golden strings below come from the approved prototype itself: its JS `edges`, `lines` and `cell` (lab prototype
 * round 2) copied unchanged into a scratch .mjs and run with node on the host, e.g.
 * `lines(4,3,edges(4,3,11))`, `cell(2,1,4,3,edges(4,3,23))`, `edges(3,3,5)` + `lines` + all 9 `cell`s.
 * PIECE is the prototype's `<path id="pc">`.
 *
 * The structural tests parse the emitted path strings themselves (not the class internals), so they prove the shape.
 *
 * @phpstan-type Segment array{string, list<array{float, float}>}
 */
final class JigsawGeometryTest extends TestCase
{
    private const string PIECE = 'M20 20L42.8 20C36.8 4.4 63.2 4.4 57.2 20L80 20L80 42.8C95.6 36.8 95.6 63.2 80 57.2L80 80L57.2 80C63.2 64.4 36.8 64.4 42.8 80L20 80L20 57.2C35.6 63.2 35.6 36.8 20 42.8Z';

    private const string LINES_4_3_SEED_11 = 'M0 100L38 100C28 126 72 126 62 100L100 100L138 100C128 74 172 74 162 100L200 100L238 100C228 126 272 126 262 100L300 100L338 100C328 126 372 126 362 100L400 100M0 200L38 200C28 226 72 226 62 200L100 200L138 200C128 174 172 174 162 200L200 200L238 200C228 174 272 174 262 200L300 200L338 200C328 226 372 226 362 200L400 200M100 0L100 38C74 28 74 72 100 62L100 100L100 138C126 128 126 172 100 162L100 200L100 238C74 228 74 272 100 262L100 300M200 0L200 38C174 28 174 72 200 62L200 100L200 138C226 128 226 172 200 162L200 200L200 238C174 228 174 272 200 262L200 300M300 0L300 38C326 28 326 72 300 62L300 100L300 138C274 128 274 172 300 162L300 200L300 238C274 228 274 272 300 262L300 300';

    private const string CELL_2_1_OF_4_3_SEED_23 = 'M200 100L238 100C228 74 272 74 262 100L300 100L300 138C326 128 326 172 300 162L300 200L262 200C272 226 228 226 238 200L200 200L200 162C226 172 226 128 200 138Z';

    private const array EDGES_3_3_SEED_5 = [
        'h' => [1 => [1, 1, -1], 2 => [-1, -1, 1]],
        'v' => [1 => [-1, 1, -1], 2 => [1, 1, 1]],
    ];

    private const string LINES_3_3_SEED_5 = 'M0 100L38 100C28 126 72 126 62 100L100 100L138 100C128 126 172 126 162 100L200 100L238 100C228 74 272 74 262 100L300 100M0 200L38 200C28 174 72 174 62 200L100 200L138 200C128 174 172 174 162 200L200 200L238 200C228 226 272 226 262 200L300 200M100 0L100 38C74 28 74 72 100 62L100 100L100 138C126 128 126 172 100 162L100 200L100 238C74 228 74 272 100 262L100 300M200 0L200 38C226 28 226 72 200 62L200 100L200 138C226 128 226 172 200 162L200 200L200 238C226 228 226 272 200 262L200 300';

    /** row-major: (0,0), (1,0), (2,0), (0,1), … */
    private const array CELLS_3_3_SEED_5 = [
        'M0 0L100 0L100 38C74 28 74 72 100 62L100 100L62 100C72 126 28 126 38 100L0 100Z',
        'M100 0L200 0L200 38C226 28 226 72 200 62L200 100L162 100C172 126 128 126 138 100L100 100L100 62C74 72 74 28 100 38Z',
        'M200 0L300 0L300 100L262 100C272 74 228 74 238 100L200 100L200 62C226 72 226 28 200 38Z',
        'M0 100L38 100C28 126 72 126 62 100L100 100L100 138C126 128 126 172 100 162L100 200L62 200C72 174 28 174 38 200L0 200Z',
        'M100 100L138 100C128 126 172 126 162 100L200 100L200 138C226 128 226 172 200 162L200 200L162 200C172 174 128 174 138 200L100 200L100 162C126 172 126 128 100 138Z',
        'M200 100L238 100C228 74 272 74 262 100L300 100L300 200L262 200C272 226 228 226 238 200L200 200L200 162C226 172 226 128 200 138Z',
        'M0 200L38 200C28 174 72 174 62 200L100 200L100 238C74 228 74 272 100 262L100 300L0 300Z',
        'M100 200L138 200C128 174 172 174 162 200L200 200L200 238C226 228 226 272 200 262L200 300L100 300L100 262C74 272 74 228 100 238Z',
        'M200 200L238 200C228 226 272 226 262 200L300 200L300 300L200 300L200 262C226 272 226 228 200 238Z',
    ];

    private const float EPSILON = 0.001;

    private JigsawGeometry $geometry;

    protected function setUp(): void
    {
        $this->geometry = new JigsawGeometry();
    }

    public function testGridLinesMatchThePrototype(): void
    {
        self::assertSame(self::LINES_4_3_SEED_11, $this->geometry->gridLines(4, 3, $this->geometry->edges(4, 3, 11)));
    }

    public function testCellMatchesThePrototype(): void
    {
        self::assertSame(self::CELL_2_1_OF_4_3_SEED_23, $this->geometry->cell(2, 1, 4, 3, $this->geometry->edges(4, 3, 23)));
    }

    public function testFull3x3GridMatchesThePrototype(): void
    {
        $edges = $this->geometry->edges(3, 3, 5);

        self::assertSame(self::EDGES_3_3_SEED_5, $edges);
        self::assertSame(self::LINES_3_3_SEED_5, $this->geometry->gridLines(3, 3, $edges));

        $cells = [];
        for ($r = 0; $r < 3; $r++) {
            for ($c = 0; $c < 3; $c++) {
                $cells[] = $this->geometry->cell($c, $r, 3, 3, $edges);
            }
        }

        self::assertSame(self::CELLS_3_3_SEED_5, $cells);
    }

    public function testSinglePieceIsThePrototypeIcon(): void
    {
        self::assertSame(self::PIECE, $this->geometry->singlePiece());
        self::assertSame(self::PIECE, $this->geometry->piece([1, 1, -1, -1], 60, 20, 20));
    }

    public function testEveryInnerSideHasOneCentredConnectorAndTheBorderIsFlat(): void
    {
        $cols = 5;
        $rows = 4;
        $edges = $this->geometry->edges($cols, $rows, 42);

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $x = $c * 100;
                $y = $r * 100;
                $sides = self::sides($this->geometry->cell($c, $r, $cols, $rows, $edges), $x, $y);
                $inner = ['top' => $r > 0, 'right' => $c < $cols - 1, 'bottom' => $r < $rows - 1, 'left' => $c > 0];
                // the coordinate index along the side, the one across it, and the side's own line (fixed coordinate)
                /** @var array<string, array{0|1, 0|1, int}> $axis */
                $axis = ['top' => [0, 1, $y], 'right' => [1, 0, $x + 100], 'bottom' => [0, 1, $y + 100], 'left' => [1, 0, $x]];
                $origin = ['top' => $x, 'right' => $y, 'bottom' => $x, 'left' => $y];

                foreach ($sides as $name => $segments) {
                    $label = sprintf('cell (%d,%d) %s', $c, $r, $name);
                    [$along, $across, $line] = $axis[$name];

                    if (!$inner[$name]) {
                        self::assertCount(1, $segments, $label . ' is one straight line');
                        self::assertSame('L', $segments[0][0], $label . ' is one straight line');
                        continue;
                    }

                    $curves = array_values(array_filter($segments, static fn (array $segment): bool => $segment[0] === 'C'));
                    self::assertCount(1, $curves, $label . ' has exactly one connector');

                    [$from, $control1, $control2, $to] = $curves[0][1];
                    $neck = [$from[$along] - $origin[$name], $to[$along] - $origin[$name]];
                    sort($neck);
                    self::assertEqualsWithDelta([38.0, 62.0], $neck, self::EPSILON, $label . ' connector is centred');
                    self::assertEqualsWithDelta($line, $from[$across], self::EPSILON, $label . ' neck starts on the side');
                    self::assertEqualsWithDelta($line, $to[$across], self::EPSILON, $label . ' neck ends on the side');
                    self::assertEqualsWithDelta(26.0, abs($control1[$across] - $line), self::EPSILON, $label . ' connector depth');
                    self::assertEqualsWithDelta($control1[$across], $control2[$across], self::EPSILON, $label . ' symmetric connector');

                    foreach ($segments as [$command, $points]) {
                        if ($command === 'L') {
                            foreach ($points as $point) {
                                self::assertEqualsWithDelta($line, $point[$across], self::EPSILON, $label . ' straight parts lie on the side');
                            }
                        }
                    }
                }
            }
        }
    }

    public function testNeighboursShareTheirEdgesExactly(): void
    {
        $cols = 5;
        $rows = 4;
        $edges = $this->geometry->edges($cols, $rows, 9);

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $sides = self::sides($this->geometry->cell($c, $r, $cols, $rows, $edges), $c * 100, $r * 100);

                if ($c < $cols - 1) {
                    $neighbour = self::sides($this->geometry->cell($c + 1, $r, $cols, $rows, $edges), ($c + 1) * 100, $r * 100);
                    self::assertSame($neighbour['left'], self::reversed($sides['right']), sprintf('(%d,%d) right = (%d,%d) left', $c, $r, $c + 1, $r));
                }

                if ($r < $rows - 1) {
                    $neighbour = self::sides($this->geometry->cell($c, $r + 1, $cols, $rows, $edges), $c * 100, ($r + 1) * 100);
                    self::assertSame($neighbour['top'], self::reversed($sides['bottom']), sprintf('(%d,%d) bottom = (%d,%d) top', $c, $r, $c, $r + 1));
                }
            }
        }
    }

    public function testPolygonOfACellIsClosedAndStaysNearTheCell(): void
    {
        $edges = $this->geometry->edges(5, 4, 3);

        // an inner cell: M + (L, 12, L) x 3 sides + (L, 12) on the left + Z repeating the start = 57
        $inner = $this->geometry->polygon($this->geometry->cell(2, 1, 5, 4, $edges));
        self::assertCount(57, $inner);
        self::assertPolygonAround($inner, 200, 100);

        // a corner cell (flat top and left): M + L + (L, 12) + L + (L, 12) + L + Z = 31
        $corner = $this->geometry->polygon($this->geometry->cell(0, 0, 5, 4, $edges));
        self::assertCount(31, $corner);
        self::assertPolygonAround($corner, 0, 0);

        self::assertCount(1 + 3 * 2 + 4 * 4 + 1 + 1, $this->geometry->polygon($this->geometry->cell(2, 1, 5, 4, $edges), 4));
        self::assertSame([20.0, 20.0], $this->geometry->polygon(self::PIECE)[0]);
    }

    public function testPolygonRefusesTheMultiLineGrid(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->geometry->polygon($this->geometry->gridLines(3, 3, $this->geometry->edges(3, 3, 1)));
    }

    public function testRectangularCellsAreTheGridsCutAndKeepTheTabsShape(): void
    {
        $edges = $this->geometry->edges(3, 2, 7);

        // At 100 × 100 the very same paths as the unit grid
        self::assertSame($this->geometry->gridLines(3, 2, $edges), $this->geometry->gridLinesIn(3, 2, $edges, 100, 100));
        for ($r = 0; $r < 2; $r++) {
            for ($c = 0; $c < 3; $c++) {
                self::assertSame($this->geometry->cell($c, $r, 3, 2, $edges), $this->geometry->cellIn($c, $r, 3, 2, $edges, 100, 100));
            }
        }

        // A flat cell (300 × 200): the tab is scaled by the shorter side, centred on its edge - its curve reaches 0.75 ×
        // 26 % of 200 out - never stretched along the longer side
        $polygon = $this->geometry->polygon($this->geometry->cellIn(0, 0, 3, 2, $edges, 300, 200));
        $xs = [0.0, ...array_column($polygon, 0)];
        $ys = [0.0, ...array_column($polygon, 1)];
        $sign = $edges['v'][1][0];
        self::assertEqualsWithDelta($sign === 1 ? 339.0 : 300.0, max($xs), 0.5);
        $bottom = $edges['h'][1][0];
        self::assertEqualsWithDelta($bottom === 1 ? 239.0 : 200.0, max($ys), 0.5);

        // A double-wide piece: no cut inside it, and the grid's lines leave that cut out
        $wide = $this->geometry->cellIn(0, 1, 3, 2, $edges, 300, 200, 2);
        self::assertStringNotContainsString('M600 200', $this->geometry->gridLinesIn(3, 2, $edges, 300, 200));
        self::assertStringContainsString('L600 200', $wide);
        $lines = $this->geometry->gridLinesIn(3, 2, $edges, 300, 200, [[1, 1]]);
        self::assertStringNotContainsString('300 200C', $lines . $wide);
        self::assertSame($this->geometry->polygon($wide)[0], [0.0, 200.0]);
    }

    /**
     * @param list<array{float, float}> $polygon
     */
    private static function assertPolygonAround(array $polygon, int $x, int $y): void
    {
        self::assertSame($polygon[0], $polygon[count($polygon) - 1], 'the polygon is closed');
        self::assertSame([(float) $x, (float) $y], $polygon[0]);

        foreach ($polygon as [$px, $py]) {
            self::assertGreaterThanOrEqual($x - 26 - self::EPSILON, $px);
            self::assertLessThanOrEqual($x + 126 + self::EPSILON, $px);
            self::assertGreaterThanOrEqual($y - 26 - self::EPSILON, $py);
            self::assertLessThanOrEqual($y + 126 + self::EPSILON, $py);
        }
    }

    /**
     * A cell's outline split at its 4 corners into sides, each a list of segments
     * ['L', [from, to]] or ['C', [from, control1, control2, to]] (points as [x, y] floats).
     *
     * @return array{top: list<Segment>, right: list<Segment>, bottom: list<Segment>, left: list<Segment>}
     */
    private static function sides(string $path, int $x, int $y): array
    {
        preg_match_all('/([MLCZ])([^MLCZ]*)/', $path, $matches, PREG_SET_ORDER);

        /** @var list<Segment> $segments */
        $segments = [];
        $start = $current = null;
        foreach ($matches as [, $command, $arguments]) {
            $numbers = array_map('floatval', preg_split('/\s+/', trim($arguments), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $points = [];
            for ($i = 0; $i + 1 < count($numbers); $i += 2) {
                $points[] = [$numbers[$i], $numbers[$i + 1]];
            }

            if ($command === 'M') {
                $start = $current = $points[0];
            } elseif ($current === null) {
                self::fail('The outline must start with M.');
            } elseif ($command === 'Z') {
                if ($current !== $start) {
                    $segments[] = ['L', [$current, $start]];
                }
            } else {
                $segments[] = [$command, [$current, ...$points]];
                $current = $points[count($points) - 1];
            }
        }

        self::assertSame([(float) $x, (float) $y], $start, 'the outline starts at the top-left corner');

        $corners = [[(float) $x + 100, (float) $y], [(float) $x + 100, (float) $y + 100], [(float) $x, (float) $y + 100], [(float) $x, (float) $y]];
        $names = ['top', 'right', 'bottom', 'left'];
        /** @var array{top: list<Segment>, right: list<Segment>, bottom: list<Segment>, left: list<Segment>} $sides */
        $sides = ['top' => [], 'right' => [], 'bottom' => [], 'left' => []];
        $side = 0;

        foreach ($segments as $segment) {
            self::assertLessThan(4, $side, 'no segment after the outline is back at its start');
            $sides[$names[$side]][] = $segment;
            if ($segment[1][count($segment[1]) - 1] === $corners[$side]) {
                $side++;
            }
        }

        self::assertSame(4, $side, 'the outline passes all 4 corners in order');

        return $sides;
    }

    /**
     * The same side traced the other way: the segments in reverse order, each with its points reversed
     * (a cubic runs backwards with its end points and its control points swapped).
     *
     * @param list<Segment> $segments
     * @return list<Segment>
     */
    private static function reversed(array $segments): array
    {
        return array_map(
            static fn (array $segment): array => [$segment[0], array_reverse($segment[1])],
            array_reverse($segments),
        );
    }
}
