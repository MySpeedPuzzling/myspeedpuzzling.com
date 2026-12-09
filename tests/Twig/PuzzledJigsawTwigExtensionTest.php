<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaicRenderer;
use SpeedPuzzling\Web\Twig\PuzzledJigsawTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PuzzledJigsawTwigExtensionTest extends TestCase
{
    public function testTheFunctionsPrintTheGeometryUnchanged(): void
    {
        $geometry = new JigsawGeometry();
        $twig = new Environment(new ArrayLoader([
            'piece' => '<path d="{{ puzzled_piece_path() }}"/>',
            'lines' => '<path d="{{ puzzled_grid_lines(4, 3, 11) }}"/>',
            'cell' => '<path d="{{ puzzled_cell(2, 1, 4, 3, 23) }}"/>',
        ]), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addExtension(new PuzzledJigsawTwigExtension($geometry, new PuzzledMosaicRenderer($geometry)));

        $piece = $geometry->singlePiece();
        $lines = $geometry->gridLines(4, 3, $geometry->edges(4, 3, 11));
        $cell = $geometry->cell(2, 1, 4, 3, $geometry->edges(4, 3, 23));

        // only path letters and numbers: HTML escaping is a no-op, the attribute carries the exact path
        foreach ([$piece, $lines, $cell] as $path) {
            self::assertMatchesRegularExpression('/^[MLCZ0-9 .\-]+$/', $path);
        }

        self::assertSame('<path d="' . $piece . '"/>', $twig->render('piece'));
        self::assertSame('<path d="' . $lines . '"/>', $twig->render('lines'));
        self::assertSame('<path d="' . $cell . '"/>', $twig->render('cell'));
    }
}
