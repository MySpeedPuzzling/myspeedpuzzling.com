<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;

/**
 * `tools/puzzled-art/geometry.json` is the Puzzled 2026 jigsaw geometry handed to the Python emblem build, so the
 * emblems draw the very same pieces as JigsawGeometry (never a second implementation). This test builds the JSON
 * from JigsawGeometry and fails when the committed file differs.
 *
 * After a deliberate change of JigsawGeometry, rewrite the file instead of comparing:
 *   UPDATE_PUZZLED_GEOMETRY=1 vendor/bin/phpunit tests/Services/Puzzled/JigsawGeometryExportTest.php
 *
 * The content:
 * - singlePiece: the icon piece (tab top and right, blank bottom and left) in a 0..100 box;
 * - pair: the two pieces of a 2x1 grid (seed 1: the left piece carries the tab, the right one the blank), left first;
 * - grid2x2: the 4 cells of a 2x2 grid (seed 11), row-major, and its inner cut lines;
 * - grid3x3: the 9 cells of a 3x3 grid (seed 7), row-major, and its inner cut lines (a big puzzle in an emblem);
 * - polygonSingle: singlePiece sampled into a closed polygon (12 points per curve, first point = last point).
 */
final class JigsawGeometryExportTest extends TestCase
{
    private const string FILE = __DIR__ . '/../../../tools/puzzled-art/geometry.json';

    public function testTheCommittedExportMatchesTheGeometry(): void
    {
        $json = json_encode(self::export(new JigsawGeometry()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";

        if (getenv('UPDATE_PUZZLED_GEOMETRY') === '1') {
            file_put_contents(self::FILE, $json);
        }

        self::assertFileExists(self::FILE);
        self::assertSame($json, file_get_contents(self::FILE), 'tools/puzzled-art/geometry.json is stale: regenerate it with UPDATE_PUZZLED_GEOMETRY=1 (see the docblock).');
    }

    /**
     * @return array<string, mixed>
     */
    private static function export(JigsawGeometry $geometry): array
    {
        $pairEdges = $geometry->edges(2, 1, 1);
        $gridEdges = $geometry->edges(2, 2, 11);
        $grid3Edges = $geometry->edges(3, 3, 7);
        $grid3Cells = [];

        for ($row = 0; $row < 3; $row++) {
            for ($col = 0; $col < 3; $col++) {
                $grid3Cells[] = $geometry->cell($col, $row, 3, 3, $grid3Edges);
            }
        }

        return [
            'version' => 1,
            'singlePiece' => [
                'path' => $geometry->singlePiece(),
                'viewBox' => '0 0 100 100',
            ],
            'pair' => [
                'cols' => 2,
                'rows' => 1,
                'seed' => 1,
                'paths' => [
                    $geometry->cell(0, 0, 2, 1, $pairEdges),
                    $geometry->cell(1, 0, 2, 1, $pairEdges),
                ],
                'viewBox' => '0 0 200 100',
            ],
            'grid2x2' => [
                'cols' => 2,
                'rows' => 2,
                'seed' => 11,
                'cells' => [
                    $geometry->cell(0, 0, 2, 2, $gridEdges),
                    $geometry->cell(1, 0, 2, 2, $gridEdges),
                    $geometry->cell(0, 1, 2, 2, $gridEdges),
                    $geometry->cell(1, 1, 2, 2, $gridEdges),
                ],
                'lines' => $geometry->gridLines(2, 2, $gridEdges),
                'viewBox' => '0 0 200 200',
            ],
            'grid3x3' => [
                'cols' => 3,
                'rows' => 3,
                'seed' => 7,
                'cells' => $grid3Cells,
                'lines' => $geometry->gridLines(3, 3, $grid3Edges),
                'viewBox' => '0 0 300 300',
            ],
            'polygonSingle' => $geometry->polygon($geometry->singlePiece()),
        ];
    }
}
