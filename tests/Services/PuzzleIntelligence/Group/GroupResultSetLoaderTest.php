<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSetLoader;

/**
 * Model v2 (H2, docs/features/pair-team-predictions/README.md): who of the members had solved the puzzle before the
 * result - strictly before by the as-of tuple (solved, tracked), never the result itself or a later solve.
 */
final class GroupResultSetLoaderTest extends TestCase
{
    public function testAKnowerSolvedThePuzzleStrictlyBefore(): void
    {
        $solved = 1_700_000_000.0;
        $tracked = 1_700_000_500.0;

        self::assertSame(0, GroupResultSetLoader::knowers([null, null], $solved, $tracked), 'A guest, a member who never logged it');
        self::assertSame(1, GroupResultSetLoader::knowers([[$solved - 86400, $solved - 86400], null], $solved, $tracked), 'The day before');
        self::assertSame(0, GroupResultSetLoader::knowers([[$solved, $tracked]], $solved, $tracked), 'The result itself (its own tuple) is no earlier solve');
        self::assertSame(1, GroupResultSetLoader::knowers([[$solved, $tracked - 1]], $solved, $tracked), 'The same solve moment, tracked a second before');
        self::assertSame(0, GroupResultSetLoader::knowers([[$solved, $tracked + 1]], $solved, $tracked), 'The same solve moment, tracked later');
        self::assertSame(0, GroupResultSetLoader::knowers([[$solved + 1, $solved + 1]], $solved, $tracked), 'Solved later');
        self::assertSame(2, GroupResultSetLoader::knowers([['1699999999.000000', '1700000999.000000'], [1.0, 1.0], null], $solved, $tracked), 'Numbers as PostgreSQL gives them');
    }
}
