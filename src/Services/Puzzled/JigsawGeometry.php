<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use InvalidArgumentException;

/**
 * Puzzled 2026: the ONLY source of jigsaw piece shapes (story slides, emblems, public page, server-drawn cards).
 *
 * A faithful port of the approved prototype shape (lab prototype round 2, JS `edges`, `lines`, `cell` and `#pc`):
 * - cell side 100; the neck spans 38 -> 62 along the edge;
 * - cubic bezier control points at 28 / 72 along the edge and +-26 across it;
 * - one tab or blank per inner side, flat outer border; neighbours share each edge exactly.
 *
 * Seeds give the same layout as the prototype (same LCG). Path strings print numbers like the JS template literals:
 * integers stay integers, other values carry at most 1 decimal ("42.8"). The one implementation: every piece the
 * story and the cards draw comes from here.
 *
 * Stateless: no per-request state, so no ResetInterface.
 *
 * @phpstan-type JigsawEdges array{h: array<int, array<int, int>>, v: array<int, array<int, int>>}
 */
final readonly class JigsawGeometry
{
    private const int SIDE = 100;
    private const int NECK_FROM = 38;
    private const int NECK_TO = 62;
    private const int CONTROL_FROM = 28;
    private const int CONTROL_TO = 72;
    private const int DEPTH = 26;

    /**
     * The prototype's edge signs: `h[y][c]` for the horizontal cut lines y = 1..rows-1 (one per column),
     * `v[c][y]` for the vertical cut lines c = 1..cols-1 (one per row). +1 bulges towards +y / +x, -1 the other way.
     *
     * @return JigsawEdges
     */
    public function edges(int $cols, int $rows, int $seed): array
    {
        $q = $seed;
        $next = static function () use (&$q): int {
            // q < 2^31, so q * 16807 < 2^46: exact in a PHP int, like the JS doubles of the prototype.
            $q = $q * 16807 % 2147483647;

            return $q % 2 !== 0 ? 1 : -1;
        };

        $h = [];
        for ($y = 1; $y < $rows; $y++) {
            $h[$y] = [];
            for ($c = 0; $c < $cols; $c++) {
                $h[$y][$c] = $next();
            }
        }

        $v = [];
        for ($c = 1; $c < $cols; $c++) {
            $v[$c] = [];
            for ($y = 0; $y < $rows; $y++) {
                $v[$c][$y] = $next();
            }
        }

        return ['h' => $h, 'v' => $v];
    }

    /**
     * All inner cut lines of a cols x rows grid as one path (JS `lines`): horizontal lines first, then vertical.
     *
     * @param JigsawEdges $edges
     */
    public function gridLines(int $cols, int $rows, array $edges): string
    {
        $d = '';

        for ($y = 1; $y < $rows; $y++) {
            $yy = $y * self::SIDE;
            $d .= 'M0 ' . $this->n($yy);
            for ($c = 0; $c < $cols; $c++) {
                $x = $c * self::SIDE;
                $k = $edges['h'][$y][$c];
                $d .= 'L' . $this->n($x + self::NECK_FROM) . ' ' . $this->n($yy)
                    . 'C' . $this->n($x + self::CONTROL_FROM) . ' ' . $this->n($yy + $k * self::DEPTH)
                    . ' ' . $this->n($x + self::CONTROL_TO) . ' ' . $this->n($yy + $k * self::DEPTH)
                    . ' ' . $this->n($x + self::NECK_TO) . ' ' . $this->n($yy)
                    . 'L' . $this->n($x + self::SIDE) . ' ' . $this->n($yy);
            }
        }

        for ($c = 1; $c < $cols; $c++) {
            $xx = $c * self::SIDE;
            $d .= 'M' . $this->n($xx) . ' 0';
            for ($y = 0; $y < $rows; $y++) {
                $yy = $y * self::SIDE;
                $k = $edges['v'][$c][$y];
                $d .= 'L' . $this->n($xx) . ' ' . $this->n($yy + self::NECK_FROM)
                    . 'C' . $this->n($xx + $k * self::DEPTH) . ' ' . $this->n($yy + self::CONTROL_FROM)
                    . ' ' . $this->n($xx + $k * self::DEPTH) . ' ' . $this->n($yy + self::CONTROL_TO)
                    . ' ' . $this->n($xx) . ' ' . $this->n($yy + self::NECK_TO)
                    . 'L' . $this->n($xx) . ' ' . $this->n($yy + self::SIDE);
            }
        }

        return $d;
    }

    /**
     * One cell of the grid, cut along the very same boundaries as gridLines() (JS `cell`), in grid units.
     *
     * @param JigsawEdges $edges
     */
    public function cell(int $c, int $r, int $cols, int $rows, array $edges): string
    {
        // the grid's bulge direction (+y / +x) translated to "outward from this cell" (+1 tab, -1 blank, 0 flat)
        $top = $r > 0 ? -$edges['h'][$r][$c] : 0;
        $right = $c < $cols - 1 ? $edges['v'][$c + 1][$r] : 0;
        $bottom = $r < $rows - 1 ? $edges['h'][$r + 1][$c] : 0;
        $left = $c > 0 ? -$edges['v'][$c][$r] : 0;

        return $this->piece([$top, $right, $bottom, $left], self::SIDE, $c * self::SIDE, $r * self::SIDE);
    }

    /**
     * The single-piece icon of the prototype (`#pc`): a 60-unit piece at offset 20 in a 0..100 box,
     * tab top and right, blank bottom and left.
     */
    public function singlePiece(): string
    {
        return $this->piece([1, 1, -1, -1], 60, 20, 20);
    }

    /**
     * One piece with chosen sides, traced clockwise from its top-left corner.
     *
     * @param list<int> $signs top, right, bottom, left: +1 tab outward, -1 blank, 0 flat
     */
    public function piece(array $signs, float $size, float $offsetX, float $offsetY): string
    {
        if (count($signs) !== 4) {
            throw new InvalidArgumentException('A piece has 4 sides: top, right, bottom, left.');
        }

        [$top, $right, $bottom, $left] = $signs;
        foreach ([$top, $right, $bottom, $left] as $sign) {
            if (!in_array($sign, [-1, 0, 1], true)) {
                throw new InvalidArgumentException('A side sign is -1 (blank), 0 (flat) or 1 (tab).');
            }
        }

        $s = $size / self::SIDE;
        // a point given in unit-cell coordinates (0..100) of this piece
        $p = fn (float $u, float $w): string => $this->n($offsetX + $u * $s) . ' ' . $this->n($offsetY + $w * $s);

        $d = 'M' . $p(0, 0);

        if ($top !== 0) {
            $k = -$top * self::DEPTH;
            $d .= 'L' . $p(self::NECK_FROM, 0)
                . 'C' . $p(self::CONTROL_FROM, $k) . ' ' . $p(self::CONTROL_TO, $k) . ' ' . $p(self::NECK_TO, 0);
        }
        $d .= 'L' . $p(self::SIDE, 0);

        if ($right !== 0) {
            $k = self::SIDE + $right * self::DEPTH;
            $d .= 'L' . $p(self::SIDE, self::NECK_FROM)
                . 'C' . $p($k, self::CONTROL_FROM) . ' ' . $p($k, self::CONTROL_TO) . ' ' . $p(self::SIDE, self::NECK_TO);
        }
        $d .= 'L' . $p(self::SIDE, self::SIDE);

        if ($bottom !== 0) {
            $k = self::SIDE + $bottom * self::DEPTH;
            $d .= 'L' . $p(self::NECK_TO, self::SIDE)
                . 'C' . $p(self::CONTROL_TO, $k) . ' ' . $p(self::CONTROL_FROM, $k) . ' ' . $p(self::NECK_FROM, self::SIDE);
        }
        $d .= 'L' . $p(0, self::SIDE);

        if ($left !== 0) {
            $k = -$left * self::DEPTH;
            $d .= 'L' . $p(0, self::NECK_TO)
                . 'C' . $p($k, self::CONTROL_TO) . ' ' . $p($k, self::CONTROL_FROM) . ' ' . $p(0, self::NECK_FROM);
        }

        return $d . 'Z';
    }

    /**
     * One piece of a grid of RECTANGULAR cells (width × height px, not the unit square): the same cut as cell(), but
     * the connector keeps its shape - it is scaled by the shorter side and centred on its edge, so a flat or tall
     * cell never stretches its tabs. $span > 1: the piece takes that many cells of its row (a double-wide piece of a
     * 3 + 2 layout) - the vertical cuts inside it are left out (gridLinesIn() leaves them out too). Pixel coordinates.
     *
     * @param JigsawEdges $edges
     */
    public function cellIn(int $c, int $r, int $cols, int $rows, array $edges, float $width, float $height, int $span = 1): string
    {
        $u = min($width, $height) / self::SIDE;
        $x0 = $c * $width;
        $y0 = $r * $height;
        $x1 = ($c + $span) * $width;
        $y1 = $y0 + $height;
        $d = 'M' . $this->n($x0) . ' ' . $this->n($y0);

        // Every edge is the grid's own cut line (its sign bulges towards +x / +y), so neighbours match exactly
        // Top, left to right: one connector per cell of the span
        for ($k = $c; $k < $c + $span; $k++) {
            if ($r > 0) {
                $d .= $this->knobAlong($k * $width, $width, $y0, $edges['h'][$r][$k], $u, true, false);
            }
        }
        $d .= 'L' . $this->n($x1) . ' ' . $this->n($y0);

        // Right, top to bottom
        if ($c + $span < $cols) {
            $d .= $this->knobAlong($y0, $height, $x1, $edges['v'][$c + $span][$r], $u, false, false);
        }
        $d .= 'L' . $this->n($x1) . ' ' . $this->n($y1);

        // Bottom, right to left
        for ($k = $c + $span - 1; $k >= $c; $k--) {
            if ($r < $rows - 1) {
                $d .= $this->knobAlong($k * $width, $width, $y1, $edges['h'][$r + 1][$k], $u, true, true);
            }
        }
        $d .= 'L' . $this->n($x0) . ' ' . $this->n($y1);

        // Left, bottom to top
        if ($c > 0) {
            $d .= $this->knobAlong($y0, $height, $x0, $edges['v'][$c][$r], $u, false, true);
        }

        return $d . 'Z';
    }

    /**
     * All inner cut lines of a grid of rectangular cells (gridLines() for cellIn()), pixel coordinates; $merged lists
     * [c, r] for each vertical cut left out (cut c between columns c - 1 and c, in row r)
     *
     * @param JigsawEdges $edges
     * @param list<array{int, int}> $merged
     */
    public function gridLinesIn(int $cols, int $rows, array $edges, float $width, float $height, array $merged = []): string
    {
        $u = min($width, $height) / self::SIDE;
        $d = '';

        for ($y = 1; $y < $rows; $y++) {
            $yy = $y * $height;
            $d .= 'M0 ' . $this->n($yy);
            for ($c = 0; $c < $cols; $c++) {
                $d .= $this->knobAlong($c * $width, $width, $yy, $edges['h'][$y][$c], $u, true, false)
                    . 'L' . $this->n(($c + 1) * $width) . ' ' . $this->n($yy);
            }
        }

        for ($c = 1; $c < $cols; $c++) {
            $xx = $c * $width;
            // One continuous line per cut, a new one only after a left-out piece of it
            $open = false;

            for ($y = 0; $y < $rows; $y++) {
                if (in_array([$c, $y], $merged, true)) {
                    $open = false;

                    continue;
                }

                $d .= ($open ? '' : 'M' . $this->n($xx) . ' ' . $this->n($y * $height))
                    . $this->knobAlong($y * $height, $height, $xx, $edges['v'][$c][$y], $u, false, false)
                    . 'L' . $this->n($xx) . ' ' . $this->n(($y + 1) * $height);
                $open = true;
            }
        }

        return $d;
    }

    /**
     * One connector on a cell's edge from $from (length $length) at $across: "L neck C control control neck", the
     * neck 12 units either side of the edge's middle, controls 22, depth 26 - units of $u (the shorter side / 100).
     * $sign +1 bulges towards +x / +y. $reverse: the edge is walked from its far end.
     */
    private function knobAlong(float $from, float $length, float $across, int $sign, float $u, bool $horizontal, bool $reverse): string
    {
        $middle = $from + $length / 2;
        $neck = (self::NECK_TO - self::NECK_FROM) / 2 * $u;
        $control = (self::CONTROL_TO - self::CONTROL_FROM) / 2 * $u;
        $bulge = $across + $sign * self::DEPTH * $u;
        $direction = $reverse ? -1 : 1;
        $p = fn (float $along, float $at): string => $horizontal
            ? $this->n($along) . ' ' . $this->n($at)
            : $this->n($at) . ' ' . $this->n($along);

        return 'L' . $p($middle - $direction * $neck, $across)
            . 'C' . $p($middle - $direction * $control, $bulge) . ' ' . $p($middle + $direction * $control, $bulge)
            . ' ' . $p($middle + $direction * $neck, $across);
    }

    /**
     * A closed polygon sampled from ONE subpath of absolute M/L/C/Z commands (what piece() and cell() emit; the
     * multi-subpath gridLines() is not a polygon and is refused). Points: the start, one per L, $samplesPerCurve
     * per C (t = 1/n .. 1), and Z repeats the start point, so the first and the last point are equal.
     * Coordinates are rounded to 3 decimals so the output is stable everywhere.
     *
     * @return list<array{float, float}>
     */
    public function polygon(string $path, int $samplesPerCurve = 12): array
    {
        if ($samplesPerCurve < 1) {
            throw new InvalidArgumentException('At least 1 sample per curve.');
        }

        preg_match_all('/([MLCZ])([^MLCZ]*)/', $path, $matches, PREG_SET_ORDER);
        if ($matches === [] || $matches[0][1] !== 'M' || implode('', array_column($matches, 0)) !== $path) {
            throw new InvalidArgumentException('Only an absolute M/L/C/Z path starting with M can be sampled.');
        }

        $points = [];
        $start = [0.0, 0.0];
        $current = [0.0, 0.0];
        $closed = false;

        foreach ($matches as $index => [, $command, $arguments]) {
            if ($closed) {
                throw new InvalidArgumentException('Only a single closed subpath can be sampled.');
            }

            $numbers = $this->numbers($arguments);

            switch ($command) {
                case 'M':
                    if ($index !== 0 || count($numbers) !== 2) {
                        throw new InvalidArgumentException('Only a single subpath can be sampled.');
                    }
                    $start = $current = [$numbers[0], $numbers[1]];
                    $points[] = $current;
                    break;
                case 'L':
                    if (count($numbers) !== 2) {
                        throw new InvalidArgumentException('L takes exactly one point.');
                    }
                    $current = [$numbers[0], $numbers[1]];
                    $points[] = $current;
                    break;
                case 'C':
                    if (count($numbers) !== 6) {
                        throw new InvalidArgumentException('C takes exactly three points.');
                    }
                    [$x1, $y1, $x2, $y2, $x, $y] = $numbers;
                    for ($i = 1; $i <= $samplesPerCurve; $i++) {
                        $t = $i / $samplesPerCurve;
                        $m = 1 - $t;
                        $points[] = [
                            $m ** 3 * $current[0] + 3 * $m ** 2 * $t * $x1 + 3 * $m * $t ** 2 * $x2 + $t ** 3 * $x,
                            $m ** 3 * $current[1] + 3 * $m ** 2 * $t * $y1 + 3 * $m * $t ** 2 * $y2 + $t ** 3 * $y,
                        ];
                    }
                    $current = [$x, $y];
                    break;
                default: // Z
                    if ($numbers !== []) {
                        throw new InvalidArgumentException('Z takes no arguments.');
                    }
                    $points[] = $start;
                    $current = $start;
                    $closed = true;
            }
        }

        if (!$closed) {
            throw new InvalidArgumentException('The path must be closed with Z.');
        }

        return array_map(
            static fn (array $point): array => [round($point[0], 3), round($point[1], 3)],
            $points,
        );
    }

    /**
     * @return list<float>
     */
    private function numbers(string $arguments): array
    {
        $parts = preg_split('/[\s,]+/', trim($arguments), -1, PREG_SPLIT_NO_EMPTY);
        $numbers = [];

        foreach ($parts === false ? [] : $parts as $part) {
            if (!is_numeric($part)) {
                throw new InvalidArgumentException(sprintf('"%s" is not a number.', $part));
            }
            $numbers[] = (float) $part;
        }

        return $numbers;
    }

    /**
     * The one number formatter of every path: at most 1 decimal, integers without ".0", never "-0" -
     * what the prototype's template literals print for its values (42.8, 4.4, 100).
     */
    private function n(float|int $value): string
    {
        $rounded = round((float) $value, 1);

        if ($rounded === 0.0) {
            return '0';
        }

        if ($rounded === floor($rounded)) {
            return (string) (int) $rounded;
        }

        return rtrim(rtrim(sprintf('%.1F', $rounded), '0'), '.');
    }
}
