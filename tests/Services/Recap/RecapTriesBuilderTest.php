<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Recap;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SpeedPuzzling\Web\Results\RecapTry;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\Recap\RecapTriesBuilder;

final class RecapTriesBuilderTest extends TestCase
{
    public function testEveryBarIsPartOfTheLongestAndSaysWhatItSaved(): void
    {
        $tries = RecapTriesBuilder::build([self::tried('a', 4000), self::tried('b', 3000), self::tried('relax', null), self::tried('c', 3500), self::tried('d', 2000)], 'd');

        self::assertNotNull($tries);
        self::assertSame([1500, 2000], [$tries->fasterThanLast, $tries->fasterThanFirst]);
        self::assertSame(['d', 'c', 'b', 'a'], self::ids($tries->tries, static fn (): bool => true), 'newest first');
        self::assertSame([50.0, 87.5, 75.0, 100.0], array_map(static fn (RecapTry $try): float => $try->share, $tries->tries));
        self::assertSame([37.5, 0.0, 25.0, 0.0], array_map(static fn (RecapTry $try): float => $try->savedShare, $tries->tries));
        self::assertSame(['d'], self::ids($tries->tries, static fn (RecapTry $try): bool => $try->isBest));
        self::assertFalse($tries->hasMore());
    }

    public function testOfManyTriesTheFirstTheFastestTheOneBeforeAndThisOneAreShown(): void
    {
        $history = [];

        foreach (range(1, 25) as $number) {
            $history[] = self::tried('t' . $number, $number === 10 ? 1000 : 3000 + $number);
        }

        $tries = RecapTriesBuilder::build($history, 't25');
        self::assertNotNull($tries);
        self::assertSame(['t25', 't24', 't10', 't1'], self::ids($tries->tries, static fn (RecapTry $try): bool => $try->shownFirst));
        self::assertTrue($tries->hasMore());
        self::assertNull($tries->fasterThanLast, 'a longer one is compared with nothing');

        // The first is the one before, the fastest and this one at once: still four
        $tries = RecapTriesBuilder::build(array_slice($history, 10), 't11');
        self::assertNotNull($tries);
        self::assertCount(RecapTriesBuilder::SHOWN, self::ids($tries->tries, static fn (RecapTry $try): bool => $try->shownFirst));
        self::assertNull($tries->fasterThanFirst);
    }

    public function testATimeThatWaitsForVerificationIsComparedWithNothing(): void
    {
        $own = RecapTriesBuilder::build([self::tried('a', 4000), self::tried('b', 100, suspicious: true)], 'b');
        self::assertNotNull($own);
        self::assertSame([null, null], [$own->fasterThanLast, $own->fasterThanFirst]);
        self::assertFalse($own->savesTime());
        self::assertSame(['a'], self::ids($own->tries, static fn (RecapTry $try): bool => $try->isBest));

        $after = RecapTriesBuilder::build([self::tried('a', 4000), self::tried('b', 100, suspicious: true), self::tried('c', 3000)], 'c');
        self::assertNotNull($after);
        self::assertSame([1000, 1000], [$after->fasterThanLast, $after->fasterThanFirst]);
        self::assertSame(['c'], self::ids($after->tries, static fn (RecapTry $try): bool => $try->isBest));

        $alone = RecapTriesBuilder::build([self::tried('a', 4000, suspicious: true), self::tried('b', 100, suspicious: true)], 'b');
        self::assertNotNull($alone);
        self::assertSame([], self::ids($alone->tries, static fn (RecapTry $try): bool => $try->isBest));
    }

    public function testOneTryIsNoHistory(): void
    {
        self::assertNull(RecapTriesBuilder::build([self::tried('a', 4000), self::tried('relax', null)], 'a'));
        self::assertNull(RecapTriesBuilder::build([self::tried('a', 4000), self::tried('b', 3000)], 'other'));
    }

    /**
     * @param list<RecapTry> $tries
     * @param callable(RecapTry): bool $which
     * @return list<string>
     */
    private static function ids(array $tries, callable $which): array
    {
        return array_map(static fn (RecapTry $try): string => $try->result->timeId, array_values(array_filter($tries, $which)));
    }

    private static function tried(string $timeId, null|int $time, bool $suspicious = false): SolvedPuzzle
    {
        $reflection = new ReflectionClass(SolvedPuzzle::class);
        $result = $reflection->newInstanceWithoutConstructor();

        foreach (['timeId' => $timeId, 'time' => $time, 'suspicious' => $suspicious] as $property => $value) {
            $reflection->getProperty($property)->setValue($result, $value);
        }

        return $result;
    }
}
