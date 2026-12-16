<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Recap;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PlayerMonthSoFar;
use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\PredictionZoneBar;
use SpeedPuzzling\Web\Results\RecapHero;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\Recap\RecapHeroBuilder;
use SpeedPuzzling\Web\Value\PredictionZone;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\RecapTextSet;

/**
 * Results and rankings have dozens of fields this class never reads: only those it reads are set.
 */
final class RecapHeroBuilderTest extends TestCase
{
    /**
     * @param array<string, mixed> $solve
     * @param null|array{int, int, int} $ranking rank, total, the player's best time
     * @param list<int> $earlier times before this one
     * @param list<string> $facts
     */
    #[DataProvider('provideResults')]
    public function testWhatThePageSaysFirst(array $solve, null|array $ranking, array $earlier, bool $isOwn, string $say, array $facts, null|int $faster = null): void
    {
        $hero = $this->build($solve, $ranking, $earlier, $isOwn);

        self::assertSame($say, $hero->say);
        self::assertSame($facts, array_map(static fn($fact): string => $fact->kind, $hero->facts));
        self::assertSame($faster, $hero->fasterThanLastTry);
        self::assertLessThanOrEqual(RecapHero::MAX_FACTS, count($hero->facts));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: null|array{int, int, int}, 2: list<int>, 3: bool, 4: string, 5: list<string>, 6?: null|int}>
     */
    public static function provideResults(): iterable
    {
        // Whoever saved the result is not in the list
        $pair = [self::puzzler()];

        yield 'first try in the upper half' => [['firstAttempt' => true], [10, 100, 3600], [], true, 'first_try', ['place', 'pace']];
        yield 'a place in the lower half is the players behind' => [['firstAttempt' => true], [80, 100, 3600], [], true, 'first_try', ['took_longer', 'pace']];
        yield 'the last one: nothing about the place' => [[], [100, 100, 3600], [], true, 'last', ['board', 'pace']];
        yield 'the first time ever' => [['firstAttempt' => true], [1, 1, 3600], [], true, 'first_ever', ['first_ever', 'pace']];
        yield 'a personal best' => [[], [10, 100, 3600], [5000, 4000], true, 'personal_best', ['faster_than_first', 'place', 'pace'], 400];
        yield 'faster than last time, no best: the place is of another time' => [[], [10, 100, 3000], [3000, 4000], true, 'faster', ['pace'], 400];
        yield 'longer than last time: warm words, nothing compared' => [[], [10, 100, 3000], [3000], true, 'again', ['pace']];
        yield 'somebody else looks: nothing of the history' => [[], [10, 100, 3600], [5000, 4000], false, 'other', ['place', 'pace']];
        yield 'a pair' => [['players' => $pair], null, [], true, 'pair', ['pace']];
        yield 'a team' => [['players' => [...$pair, self::puzzler()]], null, [], true, 'team', ['pace']];
        yield 'no time' => [['time' => null], null, [], true, 'relax', []];
        yield 'unfinished' => [['time' => null, 'piecesPlaced' => 450, 'timeLimitSeconds' => 3600], null, [], true, 'unfinished', ['pieces_left', 'pace']];
        yield 'unfinished, no limit known' => [['time' => null, 'piecesPlaced' => 450], null, [], true, 'unfinished', ['pieces_left']];
        yield 'finished after the limit' => [['time' => null, 'piecesPlaced' => 450, 'finishedLaterSeconds' => 4000], null, [], true, 'finished_later', ['pieces_left']];
        yield 'unfinished, somebody else looks' => [['time' => null, 'piecesPlaced' => 450], null, [], false, 'other_unfinished', ['pieces_left']];
        yield 'alone on the board with another time (this one waits for verification)' => [[], [1, 1, 3000], [], true, 'done', ['pace']];
    }

    public function testThePaceIsPerPersonAndTheNumbersAreTheResults(): void
    {
        $solo = $this->build([], [80, 100, 3600], [], true)->facts;
        self::assertSame(['%count%' => 20], $solo[0]->parameters);
        self::assertSame(['%ppm%' => '8.3'], $solo[1]->parameters);

        $pair = $this->build(['players' => [self::puzzler()]], null, [], true)->facts;
        self::assertSame(['%ppm%' => '4.2'], $pair[0]->parameters);

        // Placed within the hour - the later total does not slow it down
        $unfinished = $this->build(['time' => null, 'piecesPlaced' => 479, 'timeLimitSeconds' => 3600, 'secondsSpent' => 4500, 'finishedLaterSeconds' => 4500], null, [], true)->facts;
        self::assertSame(['%ppm%' => '8'], $unfinished[1]->parameters);
    }

    public function testPlayersWithTheSameTimeAreNotCountedAsSlower(): void
    {
        // Three share the last place of six
        $facts = $this->build([], [4, 6, 3600], [], true, slower: 0)->facts;

        self::assertSame('board', $facts[0]->kind);
    }

    public function testAnOlderResultAddedLaterIsNoPersonalBestWhenABetterTimeFollowed(): void
    {
        $hero = $this->build([], [10, 100, 2400], [4000], true, later: [2400]);

        self::assertSame('faster', $hero->say);
    }

    public function testATimeWaitingForVerificationIsComparedWithNothing(): void
    {
        $hero = $this->build([], null, [5000], true, suspicious: true);

        self::assertSame('done', $hero->say);
        self::assertNull($hero->fasterThanLastTry);
    }

    /**
     * @param array<string, mixed> $solve
     * @param null|array{int, int, int} $ranking
     * @param list<int> $earlier
     * @param list<int> $later
     */
    private function build(array $solve, null|array $ranking, array $earlier, bool $isOwn, bool $suspicious = false, null|int $slower = null, array $later = [], null|RecapPredictionCard $prediction = null, bool $isNewcomer = false): RecapHero
    {
        $detail = self::with(SolvedPuzzleDetail::class, [
            'timeId' => 'this', 'time' => 3600, 'piecesCount' => 500, 'players' => null, 'firstAttempt' => false,
            'piecesPlaced' => null, 'secondsSpent' => null, 'timeLimitSeconds' => null, 'finishedLaterSeconds' => null, ...$solve,
        ]);
        $history = [];

        foreach ([...$earlier, $detail->time, ...$later] as $index => $time) {
            $isThis = $index === count($earlier);
            $history[] = self::with(SolvedPuzzle::class, [
                'timeId' => $isThis ? 'this' : 'other-' . $index,
                'time' => $time,
                'suspicious' => $isThis && $suspicious,
            ]);
        }

        return (new RecapHeroBuilder(new PuzzlingTimeFormatter()))->build(
            $detail,
            $ranking === null ? null : self::with(PlayerRanking::class, ['rank' => $ranking[0], 'totalPlayers' => $ranking[1], 'time' => $ranking[2], 'slowerPlayers' => $slower ?? $ranking[1] - $ranking[0], 'boardTimes' => self::board($ranking)]),
            $prediction,
            $history,
            $isOwn,
            $isNewcomer,
        );
    }

    /**
     * @param array{int, int, int} $ranking
     * @return list<int>
     */
    private static function board(array $ranking): array
    {
        [$rank, $total, $own] = $ranking;

        return array_map(static fn (int $place): int => $own + ($place - $rank) * 10, range(1, $total));
    }

    public function testThePlaceBringsItsSmallPicture(): void
    {
        [$faster, $place, $pace] = $this->build([], [10, 100, 3600], [5000, 4000], true)->facts;
        self::assertSame([5000, 3600], $faster->numbers);
        self::assertSame([8.3], $pace->numbers);

        // Which column is the player's, then everybody in fourteen columns
        self::assertCount(15, $place->numbers);
        self::assertSame(100, array_sum(array_slice($place->numbers, 1)));
        self::assertSame(1, $place->numbers[0], 'the tenth of a hundred stands in the second column');

        // Four are drawn one by one
        self::assertSame([1, 4], $this->build([], [2, 4, 3600], [], true)->facts[0]->numbers);
    }

    #[DataProvider('provideZones')]
    public function testThePredictionSaysWhereTheTimeLanded(PredictionZone $zone, bool $backDated, string $kind, bool $full = true): void
    {
        $bar = self::with(PredictionZoneBar::class, ['range' => '53–58 min']);
        $card = self::with(RecapPredictionCard::class, ['zone' => $zone, 'backDated' => $backDated, 'textSet' => RecapTextSet::Wow, 'full' => $full, 'bar' => $bar, 'rangeText' => '53 min – 58 min']);
        $fact = $this->build([], null, [], true, prediction: $card)->facts[0];

        self::assertSame([$kind, ['%range%' => '53–58 min']], [$fact->kind, $fact->parameters]);
    }

    /**
     * @return iterable<string, array{0: PredictionZone, 1: bool, 2: string, 3?: bool}>
     */
    public static function provideZones(): iterable
    {
        yield 'wow' => [PredictionZone::Wow, false, 'prediction_wow'];
        yield 'great' => [PredictionZone::Great, false, 'prediction_great'];
        yield 'pace' => [PredictionZone::Pace, false, 'prediction_pace'];
        yield 'longer: no word about it' => [PredictionZone::Long, false, 'prediction'];
        yield 'somebody else looks: the range only' => [PredictionZone::Great, false, 'prediction', false];
        yield 'added later: no verdict' => [PredictionZone::Wow, true, 'prediction'];
    }

    public function testSmallBoardsTheLastOneAndTheFirstResultHaveTheirOwnWords(): void
    {
        self::assertSame('two_of_you', $this->build(['firstAttempt' => true], [2, 2, 3600], [], true)->say);
        self::assertSame('last', $this->build(['firstAttempt' => true], [5, 5, 3600], [], true)->say);
        self::assertSame('first_try', $this->build(['firstAttempt' => true], [4, 4, 3600], [], true)->say, 'four are no crowd to be last of');

        $newcomer = $this->build(['firstAttempt' => true], [5, 5, 3600], [], true, isNewcomer: true);
        self::assertSame('first_result', $newcomer->say);
        self::assertSame(['newcomer', 'pace'], array_map(static fn ($fact): string => $fact->kind, $newcomer->facts));
    }

    public function testAResultSaidToBeTheFirstTryIsNotCountedAsARepeat(): void
    {
        $hero = $this->build(['firstAttempt' => true], [10, 100, 3600], [3000], true);

        self::assertSame(['done', 1], [$hero->say, $hero->tries]);
    }

    public function testTheMonthFillsARowThatHasLittleToSay(): void
    {
        $month = new PlayerMonthSoFar(new DateTimeImmutable('2026-12-01'), 5, 3000, ['a.jpg'], 'this');
        self::assertSame(['month', 'month_pieces'], array_map(static fn ($fact): string => $fact->kind, RecapHeroBuilder::monthFacts($month, 'this')));
        self::assertSame(['month_solves', 'month_pieces'], array_map(static fn ($fact): string => $fact->kind, RecapHeroBuilder::monthFacts($month, 'an older one')));

        self::assertSame(['month_pieces'], array_map(static fn ($fact): string => $fact->kind, RecapHeroBuilder::monthFacts($month, 'this', isNewcomer: true)));

        $hero = $this->build([], [10, 100, 3600], [5000, 4000], true);
        self::assertFalse($hero->hasRoomForFacts());
        self::assertCount(RecapHero::MAX_FACTS, $hero->withMoreFacts(RecapHeroBuilder::monthFacts($month, 'this'))->facts);
    }

    private static function puzzler(): Puzzler
    {
        return new Puzzler(null, 'Guest', null, null, false);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $values
     * @return T
     */
    private static function with(string $class, array $values): object
    {
        $reflection = new ReflectionClass($class);
        $object = $reflection->newInstanceWithoutConstructor();

        foreach ($values as $name => $value) {
            $reflection->getProperty($name)->setValue($object, $value);
        }

        return $object;
    }
}
