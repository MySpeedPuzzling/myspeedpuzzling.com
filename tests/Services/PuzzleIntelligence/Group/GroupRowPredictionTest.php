<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Group;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowPrediction;

/**
 * The gate of step 1 (docs/features/pair-team-predictions/STATUS.md): an estimate on a puzzle without any difficulty is
 * shown rough - no "likely" range - however sure the model's own flag is
 */
final class GroupRowPredictionTest extends TestCase
{
    public function testAPuzzleWithoutAnyDifficultyIsShownRoughUnlessTheOwnEarlierTimeCarriesIt(): void
    {
        self::assertTrue(self::prediction(GroupReplay::KIND_FIRST, 'none', false)->shownAsRough());
        self::assertTrue(self::prediction(GroupReplay::KIND_REPEAT, 'none', false)->shownAsRough());
        self::assertFalse(self::prediction(GroupReplay::KIND_OWN, 'none', false)->shownAsRough());
        self::assertFalse(self::prediction(GroupReplay::KIND_FIRST, 'image', false)->shownAsRough());
        self::assertFalse(self::prediction(GroupReplay::KIND_FIRST, 'median', false)->shownAsRough());
        self::assertTrue(self::prediction(GroupReplay::KIND_FIRST, 'median', true)->shownAsRough());
        self::assertTrue(self::prediction(GroupReplay::KIND_FIRST, 'median', null)->shownAsRough());
    }

    private static function prediction(string $kind, string $source, null|bool $rough): GroupRowPrediction
    {
        return new GroupRowPrediction(
            centre: 8.0,
            window: [7.6, 7.8, 8.2, 8.4],
            kind: $kind,
            logDifficulty: 0.0,
            source: $source,
            base: 8.0,
            synergy: 0.0,
            puzzleOffset: null,
            expectedError: 0.1,
            rough: $rough,
            bucket: 'b',
            baselineCentre: null,
            baselineWindow: null,
        );
    }
}
