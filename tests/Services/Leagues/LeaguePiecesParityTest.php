<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SpeedPuzzling\Web\Query\GetStandingResults;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Services\Leagues\LeaguePieces;
use SpeedPuzzling\Web\Value\RoundEntryPuzzle;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * LeaguePieces is the event standings' pieces rule (plan #23): the same answer as GetStandingResults' own
 * publicPiecesCount() / noShowPiecesCount() for every round shape - so a league cell and a standing cell of the same
 * entry score the same (a penalty per missing piece, an unfinished pick entry, a no-show).
 */
final class LeaguePiecesParityTest extends TestCase
{
    private const string A = '018d0060-0000-0000-0000-00000000aaa1';
    private const string B = '018d0060-0000-0000-0000-00000000aaa2';
    private const string C = '018d0060-0000-0000-0000-00000000aaa3';

    /**
     * @return iterable<string, array{string, null|int, null|int, array<string, int>, null|RoundEntryPuzzles}>
     */
    public static function rounds(): iterable
    {
        $pieces = [self::A => 500, self::B => 1000, self::C => 750];

        yield 'one puzzle' => ['total', null, 1000, [self::B => 1000], null];
        yield 'all puzzles' => ['total', null, 2250, $pieces, null];
        yield 'no puzzle known' => ['total', null, null, [], null];
        yield 'pick 1, chosen' => ['pick', 1, 2250, $pieces, RoundEntryPuzzles::of([new RoundEntryPuzzle(self::A, true, 1800)])];
        yield 'pick 1, unfinished' => ['pick', 1, 2250, $pieces, RoundEntryPuzzles::of([new RoundEntryPuzzle(self::C, false, piecesPlaced: 400)])];
        yield 'pick 1, none chosen' => ['pick', 1, 2250, $pieces, null];
        yield 'pick 2, one of two chosen' => ['pick', 2, 2250, $pieces, RoundEntryPuzzles::of([new RoundEntryPuzzle(self::A, true, 1800)])];
        yield 'pick 2, both chosen' => ['pick', 2, 2250, $pieces, RoundEntryPuzzles::of([new RoundEntryPuzzle(self::A, true, 1800), new RoundEntryPuzzle(self::C, true, 3600)])];
        yield 'pick without K' => ['pick', null, 2250, $pieces, null];
        yield 'pick without puzzles' => ['pick', 1, null, [], null];
    }

    /**
     * @param array<string, int> $piecesByRoundPuzzle
     */
    #[DataProvider('rounds')]
    public function testTheSamePiecesAsTheEventStandings(string $format, null|int $toSolve, null|int $piecesTotal, array $piecesByRoundPuzzle, null|RoundEntryPuzzles $puzzles): void
    {
        $round = [
            'id' => 'r',
            'name' => 'Round',
            'slug' => null,
            'category' => 'duo',
            'minutes_limit' => 90,
            'published' => true,
            'puzzle_format' => $format,
            'puzzles_to_solve' => $toSolve,
            'puzzles_count' => count($piecesByRoundPuzzle),
            'pieces_total' => $piecesTotal,
            'pieces_by_round_puzzle' => $piecesByRoundPuzzle,
            'labels_by_round_puzzle' => [],
        ];
        $entry = new PublishedRoundEntry(
            ref: RoundEntryRef::team('018d0060-0000-0000-0000-00000000bbb1'),
            rank: 1,
            result: RoundEntryResult::finished(3600),
            qualified: false,
            isTeam: true,
            teamName: null,
            entrants: [],
            isViewers: false,
            puzzles: $puzzles,
        );

        self::assertSame(
            (new ReflectionMethod(GetStandingResults::class, 'publicPiecesCount'))->invoke(null, $round, $entry),
            LeaguePieces::ofEntry($format, $toSolve, $piecesTotal, $piecesByRoundPuzzle, $puzzles),
        );
        self::assertSame(
            (new ReflectionMethod(GetStandingResults::class, 'noShowPiecesCount'))->invoke(null, $round),
            LeaguePieces::noShow($format, $toSolve, $piecesTotal, $piecesByRoundPuzzle),
        );
    }
}
