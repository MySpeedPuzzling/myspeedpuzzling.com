<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PublishedDivisionRanking;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\TimeGap;

final class PublishedDivisionRankingTest extends TestCase
{
    /**
     * The four groups of a round with extra time (docs/features/online-competitions/extra-time.md): only the times within
     * the limit are behind one another - no gap for pieces placed, none in the extra time, none from one group to the next.
     */
    public function testOnlyFinishesWithinTheLimitAreBehindOneAnother(): void
    {
        self::assertSame([
            [null, null],
            [112, 112],
            [344, 232],
            // As fast as the one above: the same gaps
            [344, 232],
            // In the extra time: finished
            [null, null],
            [null, null],
            // Stopped at the limit, kept going
            [null, null],
            [null, null],
        ], self::gaps(
            RoundEntryResult::finished(3300),
            RoundEntryResult::finished(3412),
            RoundEntryResult::finished(3644),
            RoundEntryResult::finished(3644),
            RoundEntryResult::finished(5488)->withExtraTime(true),
            RoundEntryResult::finished(5530)->withExtraTime(true),
            RoundEntryResult::unfinished(702),
            RoundEntryResult::unfinished(940)->withExtraTime(true),
        ));
    }

    public function testEverybodyAsFastAsTheFastestIsBehindNobody(): void
    {
        self::assertSame([[null, null], [null, null], [60, 60]], self::gaps(
            RoundEntryResult::finished(3300),
            RoundEntryResult::finished(3300),
            RoundEntryResult::finished(3360),
        ));
    }

    /**
     * @return list<array{null|int, null|int}>
     */
    private static function gaps(RoundEntryResult ...$results): array
    {
        $entries = [];

        foreach (array_values($results) as $index => $result) {
            $entries[] = new PublishedRoundEntry(
                ref: RoundEntryRef::participantRound(Uuid::uuid7()->toString()),
                rank: $index + 1,
                result: $result,
                qualified: false,
                isTeam: false,
                teamName: null,
                entrants: [],
                isViewers: false,
            );
        }

        return array_map(
            static fn (TimeGap $gap): array => [$gap->toFastest, $gap->toAbove],
            array_values(new PublishedDivisionRanking(null, $entries)->gaps()),
        );
    }
}
