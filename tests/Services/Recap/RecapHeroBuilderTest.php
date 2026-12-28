<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Recap;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\RecapHero;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\Recap\RecapHeroBuilder;
use SpeedPuzzling\Web\Value\Puzzler;

/**
 * Results and rankings have dozens of fields this class never reads: only those it reads are set.
 */
final class RecapHeroBuilderTest extends TestCase
{
    /**
     * @param array<string, mixed> $solve
     * @param null|array{int, int, int} $ranking rank, total, the player's best time
     * @param list<int> $earlier times before this one
     */
    #[DataProvider('provideResults')]
    public function testWhatThePageSaysFirst(array $solve, null|array $ranking, array $earlier, bool $isOwn, string $say, null|int $faster = null): void
    {
        $hero = $this->build($solve, $ranking, $earlier, $isOwn);

        self::assertSame($say, $hero->say);
        self::assertSame($faster, $hero->fasterThanLastTry);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: null|array{int, int, int}, 2: list<int>, 3: bool, 4: string, 5?: null|int}>
     */
    public static function provideResults(): iterable
    {
        // Whoever saved the result is not in the list
        $pair = [self::puzzler()];

        yield 'first try in the upper half' => [['firstAttempt' => true], [10, 100, 3600], [], true, 'first_try'];
        yield 'a place in the lower half is the players behind' => [['firstAttempt' => true], [80, 100, 3600], [], true, 'first_try'];
        yield 'the last one: nothing about the place' => [[], [100, 100, 3600], [], true, 'last'];
        yield 'the first time ever' => [['firstAttempt' => true], [1, 1, 3600], [], true, 'first_ever'];
        yield 'a personal best' => [[], [10, 100, 3600], [5000, 4000], true, 'personal_best', 400];
        yield 'faster than last time, no best: the place is of another time' => [[], [10, 100, 3000], [3000, 4000], true, 'faster', 400];
        yield 'longer than last time: warm words, nothing compared' => [[], [10, 100, 3000], [3000], true, 'again'];
        yield 'somebody else looks: nothing of the history' => [[], [10, 100, 3600], [5000, 4000], false, 'other'];
        yield 'a pair' => [['players' => $pair], null, [], true, 'pair'];
        yield 'a team' => [['players' => [...$pair, self::puzzler()]], null, [], true, 'team'];
        yield 'no time' => [['time' => null], null, [], true, 'relax'];
        yield 'unfinished' => [['time' => null, 'piecesPlaced' => 450, 'timeLimitSeconds' => 3600], null, [], true, 'unfinished'];
        yield 'unfinished, no limit known' => [['time' => null, 'piecesPlaced' => 450], null, [], true, 'unfinished'];
        yield 'finished after the limit' => [['time' => null, 'piecesPlaced' => 450, 'finishedLaterSeconds' => 4000], null, [], true, 'finished_later'];
        yield 'unfinished, somebody else looks' => [['time' => null, 'piecesPlaced' => 450], null, [], false, 'other_unfinished'];
        yield 'alone on the board with another time (this one waits for verification)' => [[], [1, 1, 3000], [], true, 'done'];
    }

    public function testThePaceIsPerPerson(): void
    {
        self::assertSame(8.33, $this->build([], [80, 100, 3600], [], true)->ppm);
        self::assertSame(4.17, $this->build(['players' => [self::puzzler()]], null, [], true)->ppm);

        // Placed within the hour - the later total does not slow it down
        self::assertSame(7.98, $this->build(['time' => null, 'piecesPlaced' => 479, 'timeLimitSeconds' => 3600, 'secondsSpent' => 4500, 'finishedLaterSeconds' => 4500], null, [], true)->ppm);
        self::assertNull($this->build(['time' => null, 'piecesPlaced' => 450], null, [], true)->ppm, 'no limit known');
        self::assertNull($this->build(['time' => null], null, [], true)->ppm);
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
    private function build(array $solve, null|array $ranking, array $earlier, bool $isOwn, bool $suspicious = false, array $later = [], bool $isNewcomer = false): RecapHero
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

        return (new RecapHeroBuilder())->build(
            $detail,
            $ranking === null ? null : self::with(PlayerRanking::class, ['rank' => $ranking[0], 'totalPlayers' => $ranking[1], 'time' => $ranking[2]]),
            $history,
            $isOwn,
            $isNewcomer,
        );
    }

    public function testSmallBoardsTheLastOneAndTheFirstResultHaveTheirOwnWords(): void
    {
        self::assertSame('two_of_you', $this->build(['firstAttempt' => true], [2, 2, 3600], [], true)->say);
        self::assertSame('last', $this->build(['firstAttempt' => true], [5, 5, 3600], [], true)->say);
        self::assertSame('first_try', $this->build(['firstAttempt' => true], [4, 4, 3600], [], true)->say, 'four are no crowd to be last of');

        $newcomer = $this->build(['firstAttempt' => true], [5, 5, 3600], [], true, isNewcomer: true);
        self::assertSame('first_result', $newcomer->say);
    }

    public function testAResultSaidToBeTheFirstTryIsNotCountedAsARepeat(): void
    {
        $hero = $this->build(['firstAttempt' => true], [10, 100, 3600], [3000], true);

        self::assertSame(['done', 1], [$hero->say, $hero->tries]);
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
