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
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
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
        yield 'the last one: nothing about the place' => [[], [100, 100, 3600], [], true, 'done', ['board', 'pace']];
        yield 'the first time ever' => [['firstAttempt' => true], [1, 1, 3600], [], true, 'first_ever', ['first_ever', 'pace']];
        yield 'a personal best' => [[], [10, 100, 3600], [5000, 4000], true, 'personal_best', ['faster_than_first', 'place', 'pace'], 400];
        yield 'faster than last time, no best: the place is of another time' => [[], [10, 100, 3000], [3000, 4000], true, 'faster', ['pace'], 400];
        yield 'longer than last time: warm words, nothing compared' => [[], [10, 100, 3000], [3000], true, 'again', ['pace']];
        yield 'somebody else looks: nothing of the history' => [[], [10, 100, 3600], [5000, 4000], false, 'other', ['place', 'pace']];
        yield 'a pair' => [['players' => $pair], null, [], true, 'pair', ['pace']];
        yield 'a team' => [['players' => [...$pair, self::puzzler()]], null, [], true, 'team', ['pace']];
        yield 'no time' => [['time' => null], null, [], true, 'relax', []];
        yield 'unfinished' => [['time' => null, 'piecesPlaced' => 450, 'secondsSpent' => 3600], null, [], true, 'unfinished', ['pieces_left', 'pace']];
    }

    public function testThePaceIsPerPersonAndTheNumbersAreTheResults(): void
    {
        $solo = $this->build([], [80, 100, 3600], [], true)->facts;
        self::assertSame(['%count%' => 20], $solo[0]->parameters);
        self::assertSame(['%ppm%' => '8.3'], $solo[1]->parameters);

        $pair = $this->build(['players' => [self::puzzler()]], null, [], true)->facts;
        self::assertSame(['%ppm%' => '4.2'], $pair[0]->parameters);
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
     */
    private function build(array $solve, null|array $ranking, array $earlier, bool $isOwn, bool $suspicious = false): RecapHero
    {
        $detail = self::with(SolvedPuzzleDetail::class, [
            'timeId' => 'this', 'time' => 3600, 'piecesCount' => 500, 'players' => null, 'firstAttempt' => false,
            'piecesPlaced' => null, 'secondsSpent' => null, ...$solve,
        ]);
        $history = [];

        foreach ([...$earlier, $detail->time] as $index => $time) {
            $isThis = $index === count($earlier);
            $history[] = self::with(SolvedPuzzle::class, [
                'timeId' => $isThis ? 'this' : 'earlier-' . $index,
                'time' => $time,
                'suspicious' => $isThis && $suspicious,
            ]);
        }

        return (new RecapHeroBuilder(new PuzzlingTimeFormatter()))->build(
            $detail,
            $ranking === null ? null : self::with(PlayerRanking::class, ['rank' => $ranking[0], 'totalPlayers' => $ranking[1], 'time' => $ranking[2]]),
            null,
            $history,
            $isOwn,
        );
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
