<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Closure;
use Fiber;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * The rule of every shared answer (SharedAnswers): built from reads that began after the request did, or of the generation
 * current when it began and within its age limit. `$database` is the committed value an answer is built from; an order of
 * events is an order of Fibers (ConcurrentRequestsCache), never a wait.
 */
final class SharedAnswersTest extends TestCase
{
    private const string GENERATION = 'generation';
    private const int SECONDS = 2;

    private ConcurrentRequestsCache $cache;
    private MockClock $clock;
    private SharedAnswers $answers;
    private int $database = 0;
    private int $builds = 0;

    protected function setUp(): void
    {
        $this->cache = new ConcurrentRequestsCache();
        $this->clock = new MockClock(TestClock::now());
        $this->answers = $this->answers(new NullLogger());
    }

    public function testAnAnswerIsBuiltOnceUntilSomethingIsWritten(): void
    {
        self::assertSame('0 0', $this->ask() . ' ' . $this->ask());
        self::assertSame(1, $this->builds);

        $this->database = 1;
        self::assertSame(0, $this->ask(), 'nobody said so');

        $this->answers->changed(self::GENERATION);
        self::assertSame('1 1', $this->ask() . ' ' . $this->ask());
        self::assertSame(2, $this->builds);
    }

    /**
     * 150 pages read right after one write: one of them builds, the others wait for it
     */
    public function testABurstOf150ReadsAfterAWriteBuildsOnce(): void
    {
        $this->ask();
        $this->database = 1;
        $this->answers->changed(self::GENERATION);
        $this->builds = 0;
        $this->cache->at = self::letOthersIn();

        self::assertSame(array_fill(0, 150, 1), $this->together(array_fill(0, 150, fn (): int => $this->ask())));
        self::assertSame(1, $this->builds);
    }

    /**
     * ... also when building takes longer than an answer is worth: those who came while it was built take the next one
     */
    public function testABurstOverASlowBuildBuildsTwiceAtMost(): void
    {
        $this->cache->at = self::letOthersIn();
        $slow = fn (): int => $this->answers->get('answer', self::SECONDS, [self::GENERATION], function (): int {
            $this->builds++;
            $value = $this->database;
            $this->clock->sleep(self::SECONDS + 1);
            Fiber::suspend();

            return $value;
        });

        $this->together(array_fill(0, 150, $slow));

        self::assertLessThanOrEqual(2, $this->builds);
    }

    /**
     * Any order of 12 readers and 4 writers, 400 orders (each from its own seed, the same on every run), half of them
     * without a lock: nobody ever gets less than what was committed and forgotten when they began
     */
    public function testInNoOrderOfReadersAndWritersAnybodyGetsWhatWasBeforeTheyBegan(): void
    {
        for ($seed = 0; $seed < 400; $seed++) {
            $this->setUp();
            $this->cache->locks = $seed % 2 === 0;
            $this->database = 0;
            $forgotten = 0;
            $random = new Randomizer(new Mt19937($seed));
            $requests = [];

            for ($request = 0; $request < 16; $request++) {
                $requests[] = $request % 4 === 3
                    ? function () use (&$forgotten): void {
                        $written = ++$this->database;
                        Fiber::suspend();
                        $this->answers->changed(self::GENERATION);
                        $forgotten = max($forgotten, $written);
                    }
                    : function () use (&$forgotten, $seed): void {
                        $known = $forgotten;
                        self::assertGreaterThanOrEqual($known, $this->ask(Fiber::suspend(...)), 'order ' . $seed);
                    };
            }

            $this->cache->at = static function () use ($random): void {
                // Now and then a request does several steps at once
                if ($random->getInt(0, 3) > 0) {
                    Fiber::suspend();
                }
            };
            $this->together($requests, $random);
        }
    }

    /**
     * A write in between two lookups of the generation finds one in place at every step - never none, which would mean that
     * nobody wrote lately
     */
    public function testAWriteReplacesTheGenerationInPlace(): void
    {
        $this->answers->changed(self::GENERATION);
        $seen = [$this->answers->generation(self::GENERATION)];
        $this->cache->at = function () use (&$seen): void {
            $at = $this->cache->at;
            $this->cache->at = null;
            $seen[] = $this->answers->generation(self::GENERATION);
            $this->cache->at = $at;
        };
        $this->answers->changed(self::GENERATION);

        self::assertNotContains(null, $seen);
        self::assertCount(2, array_unique($seen));
    }

    /**
     * Two writes at once: whichever generation stays, nobody finds an answer from before either
     */
    public function testTwoWritesAtTheSameMoment(): void
    {
        $this->cache->at = self::letOthersIn();
        $late = $this->begin(fn () => $this->ask());

        while (!$this->cache->isBuilding()) {
            $late->resume();
        }

        $write = function (): void {
            $this->database++;
            $this->answers->changed(self::GENERATION);
        };
        $first = $this->begin($write);
        $second = $this->begin($write);
        $second->isTerminated() || $this->finish($second);
        $first->isTerminated() || $this->finish($first);
        $this->finish($late);
        $this->cache->at = null;

        self::assertSame(2, $this->ask());
    }

    /**
     * Redis keeps a lifetime of 2 s for up to 3: the age limit is the answer's own
     */
    public function testAnAnswerOlderThanItsLimitIsBuiltAnew(): void
    {
        $this->ask();
        $this->database = 1;
        $this->clock->sleep(self::SECONDS);
        self::assertSame(0, $this->ask(), 'as old as it may be');

        $this->clock->sleep(0.001);
        self::assertSame(1, $this->ask());
        self::assertSame(2, $this->builds);
    }

    /**
     * An answer from before any write, its build so slow that the write's generation is gone again when it is stored
     */
    public function testAnAnswerThatOutlivedEveryGenerationIsTooOld(): void
    {
        $slow = $this->begin(fn () => $this->ask(Fiber::suspend(...)));
        $this->database = 1;
        $this->answers->changed(self::GENERATION);
        $this->clock->sleep(SharedAnswers::GENERATION_SECONDS + 1);
        $this->cache->delete(self::GENERATION);
        $this->finish($slow);

        self::assertNull($this->answers->generation(self::GENERATION));
        self::assertSame(1, $this->ask());
    }

    /**
     * Twice an answer too old, and from before the request began: it builds its own
     */
    public function testWhatComesBackTooOldTwiceIsNotGiven(): void
    {
        $this->cache->locks = false;
        $old = [$this->begin(fn () => $this->ask(Fiber::suspend(...))), $this->begin(fn () => $this->ask(Fiber::suspend(...)))];
        $this->database = 1;
        $this->clock->sleep(self::SECONDS + 1);
        $this->finish($old[0]);
        $this->cache->at = function (string $moment) use ($old): void {
            if ($moment === 'deleted' && !$old[1]->isTerminated()) {
                $this->finish($old[1]);
            }
        };

        self::assertSame(1, $this->ask());
    }

    public function testAnAnswerMadeOfTwoThingsIsForgottenWithEither(): void
    {
        $keys = ['link', 'event'];
        $ask = fn (): int => $this->answers->get('answer', self::SECONDS, $keys, fn (): int => $this->database);
        $ask();

        foreach ($keys as $key) {
            $this->database++;
            $this->answers->changed($key);
            self::assertSame($this->database, $ask(), $key);
        }
    }

    /**
     * The lounge's is made of the people and of the boards of every round that runs: one read of the cache for them all
     */
    public function testTheGenerationsAreReadAtOnce(): void
    {
        $keys = ['own', 'people', 'board-1', 'board-2'];
        $build = fn (): int => $this->database;
        self::assertSame(0, $this->answers->get('answer', self::SECONDS, $keys, $build));
        $this->answers->changed('people');
        $this->answers->changed('board-2');
        $this->cache->multiReads();
        $looks = [];
        $this->cache->at = static function (string $moment, string $key) use (&$looks, $keys): void {
            if ($moment === 'read' && in_array($key, $keys, true)) {
                $looks[] = $key;
            }
        };

        $this->database = 1;
        self::assertSame(1, $this->answers->get('answer', self::SECONDS, $keys, $build));
        self::assertSame([[$keys], []], [$this->cache->multiReads(), $looks]);

        $this->database = 2;
        self::assertSame(1, $this->answers->get('answer', self::SECONDS, array_reverse($keys), $build), 'the same answer, whatever order they are named in');
    }

    /**
     * A dropped connection: the second try stores it, nothing to tell
     */
    public function testAGenerationTheCacheRefusesOnceIsStoredAtTheSecondTry(): void
    {
        $logger = new BufferingLogger();
        $this->ask();
        $this->database = 1;
        $this->cache->refusedSaves = 1;
        $this->answers($logger)->changed(self::GENERATION);

        self::assertSame([1, []], [$this->ask(), self::logged($logger)]);
        self::assertNotNull($this->answers->generation(self::GENERATION));
    }

    /**
     * A full cache stores nothing, and still deletes: the answers kept under the generation of before are not found any more
     */
    public function testAFullCacheStillGivesNoAnswerOfTheGenerationBefore(): void
    {
        $logger = new BufferingLogger();
        $this->answers->changed(self::GENERATION);
        self::assertSame(0, $this->ask());
        $this->database = 1;
        $this->cache->refusedSaves = PHP_INT_MAX;
        $this->answers($logger)->changed(self::GENERATION);

        self::assertSame(1, $this->ask());
        self::assertSame([['warning', ['generation_key' => self::GENERATION, 'old_generation_deleted' => true]]], self::logged($logger));
    }

    /**
     * A cache that does nothing any more: the write goes on, what was kept is given until its age limit - and no longer
     */
    public function testWithALostCacheTheAgeLimitIsWhatIsLeft(): void
    {
        $logger = new BufferingLogger();
        $this->ask();
        $this->database = 1;
        $this->cache->refusedSaves = PHP_INT_MAX;
        $this->cache->deletes = false;
        $this->answers($logger)->changed(self::GENERATION);
        self::assertSame([['warning', ['generation_key' => self::GENERATION, 'old_generation_deleted' => false]]], self::logged($logger));

        self::assertSame(0, $this->ask(), 'the age limit is all that is left');
        $this->clock->sleep(self::SECONDS + 0.1);
        self::assertSame(1, $this->ask());
    }

    public function testALookFindsWhatIsKeptAndBuildsNothing(): void
    {
        self::assertNull($this->answers->peek('answer', [self::GENERATION]));
        $this->database = 7;
        $this->ask();
        self::assertSame(7, $this->answers->peek('answer', [self::GENERATION]));

        $this->answers->changed(self::GENERATION);
        self::assertNull($this->answers->peek('answer', [self::GENERATION]));
        self::assertSame(1, $this->builds);
    }

    /**
     * @param null|Closure(): mixed $afterReading another request may come in after the database was read
     */
    private function ask(null|Closure $afterReading = null): int
    {
        return $this->answers->get('answer', self::SECONDS, [self::GENERATION], function () use ($afterReading): int {
            $this->builds++;
            $value = $this->database;
            $afterReading?->__invoke();

            return $value;
        });
    }

    /**
     * At every step of a request the others go on
     *
     * @return Closure(string, string): void
     */
    private static function letOthersIn(): Closure
    {
        return static function (): void {
            Fiber::suspend();
        };
    }

    /**
     * @param Closure(): mixed $request
     * @return Fiber<void, void, mixed, mixed>
     */
    private function begin(Closure $request): Fiber
    {
        $fiber = new Fiber($request);
        $fiber->start();

        return $fiber;
    }

    /**
     * @param Fiber<void, void, mixed, mixed> $fiber
     */
    private function finish(Fiber $fiber): void
    {
        while (!$fiber->isTerminated()) {
            $fiber->resume();
        }
    }

    /**
     * Runs all the requests at once, one step of one of them at a time - in turns, or in a random order
     *
     * @param list<Closure(): mixed> $requests
     * @return list<mixed> their answers
     */
    private function together(array $requests, null|Randomizer $random = null): array
    {
        $fibers = array_map(static fn (Closure $request): Fiber => new Fiber($request), $requests);

        while (($open = array_values(array_filter($fibers, static fn (Fiber $fiber): bool => !$fiber->isTerminated()))) !== []) {
            foreach ($random === null ? $open : [$open[$random->getInt(0, count($open) - 1)]] as $fiber) {
                $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            }
        }

        return array_map(static fn (Fiber $fiber): mixed => $fiber->getReturn(), $fibers);
    }

    private function answers(LoggerInterface $logger): SharedAnswers
    {
        return new SharedAnswers($this->cache, $this->cache, $this->clock, $logger);
    }

    /**
     * @return list<array{string, array<string, mixed>}> level and context
     */
    private static function logged(BufferingLogger $logger): array
    {
        /** @var list<array{string, string, array<string, mixed>}> $logs */
        $logs = $logger->cleanLogs();

        return array_map(static fn (array $log): array => [$log[0], $log[2]], $logs);
    }
}
