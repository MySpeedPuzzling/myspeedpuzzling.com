<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaicRenderer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Puzzled 2026 jigsaw pieces as SVG path strings, all from JigsawGeometry (the only source of piece shapes):
 * `<path d="{{ puzzled_piece_path() }}">` (the single-piece icon, 0..100 box),
 * `{{ puzzled_grid_lines(cols, rows, seed) }}` (inner cut lines, cell side 100),
 * `{{ puzzled_cell(c, r, cols, rows, seed) }}` (one cell of that same grid - it fits its hole exactly),
 * `{{ puzzled_mosaic_piece_path() }}` (the colour mosaic's piece, 0..PuzzledMosaicRenderer::SIZE box).
 * The paths hold only M/L/C/Z, digits, dots, minus signs and spaces, so escaping leaves them unchanged.
 */
final class PuzzledJigsawTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly JigsawGeometry $geometry,
        private readonly PuzzledMosaicRenderer $mosaicRenderer,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_piece_path', $this->geometry->singlePiece(...)),
            new TwigFunction('puzzled_grid_lines', fn (int $cols, int $rows, int $seed): string => $this->geometry->gridLines($cols, $rows, $this->geometry->edges($cols, $rows, $seed))),
            new TwigFunction('puzzled_mosaic_piece_path', $this->mosaicRenderer->piecePath(...)),
            new TwigFunction('puzzled_cell', fn (int $c, int $r, int $cols, int $rows, int $seed): string => $this->geometry->cell($c, $r, $cols, $rows, $this->geometry->edges($cols, $rows, $seed))),
        ];
    }
}
