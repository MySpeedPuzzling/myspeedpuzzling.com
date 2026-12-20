<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Closure;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * An answer worked out once and given to everybody who asks within its seconds (the lounge, the stage, the live board, the
 * people of an event, the lookup of a link) - 150 pages read it right after a signal, and keep what they got for half a
 * minute. So, always:
 *
 * **An answer given to a request was either built from database reads that began after the request began, or it carries the
 * generation that was current when the request began and is within its age limit.**
 *
 * - **A generation** is a random id in the shared cache, one per thing written to (`$generationKeys`); changed() puts a new
 *   one over the old one **in place** - never deleted first: a reader must never find none in the middle of a write. None =
 *   nothing was written for longer than GENERATION_SECONDS, which outlives every answer's age limit. changed() is called
 *   once the write is committed, before anybody is told of it.
 * - **The generation is part of the answer's key**, read before the answer is looked up or built. So an answer is found
 *   only by who knows the same generation: one built from before a write is never found after it, however late it is stored
 *   and whoever's lock it comes through (Symfony's LockRegistry gives those who wait what the one they waited for stored),
 *   and nobody has to throw away an answer of somebody else. All who read after a write wait for **one** build.
 * - **The age limit** is checked here: the cache rounds a lifetime up by as much as a second, and a slow build is stored
 *   with a full lifetime. An answer too old is dropped and asked for once more; what comes back may be older than its limit
 *   only when its build began after this request did. Else the request builds one for itself. So an answer whose building
 *   takes longer than its limit is shared only by those who asked before the building began.
 * - **An answer made of another one** (the lounge: who still solves comes from the people and the boards) names that one's
 *   generations among its own `$generationKeys`: the rule then holds for the whole, whichever of them is written and
 *   forgotten first. Its parts may be as old as their own limits on top of its own.
 * - **The cache refuses to store a new generation** (changed() - full, gone): logged, the request goes on. All that is
 *   certain then is the age limit (with those of its parts): nobody is told "now", an outdated answer is gone within seconds.
 *
 * **What `$build` may use:** what it reads itself - and rows the entity manager holds from earlier in the request are not
 * read, however often a query returns them. So it reads by SQL, clears the entity manager first, or refreshes the rows
 * (`Query::HINT_REFRESH`); anything read earlier and handed to it belongs into `$key` (LoungeDay::stateHash()).
 */
final readonly class SharedAnswers
{
    public const int GENERATION_SECONDS = 120;

    public function __construct(
        private CacheInterface $cache,
        private CacheItemPoolInterface $pool,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @template T
     * @param int $seconds the age limit - `$build` may shorten the lifetime of one answer (`ItemInterface::expiresAfter()`)
     * @param list<string> $generationKeys what it is made of (changed())
     * @param Closure(null|ItemInterface): T $build reads the database anew (above) - null: nothing is kept of this one
     * @return T
     */
    public function get(string $key, int $seconds, array $generationKeys, Closure $build): mixed
    {
        $beganAtMs = $this->nowMs();
        // Before the answer is looked up or built: it is never newer than the generation it is kept under
        $key = $this->keyNow($key, $generationKeys);
        $compute = function (ItemInterface $item) use ($seconds, $build): array {
            $item->expiresAfter($seconds);

            // Before the database is read: never newer than it says
            return ['builtAtMs' => $this->nowMs(), 'answer' => $build($item)];
        };

        for ($try = 0; $try < 2; $try++) {
            /** @var array{builtAtMs: int, answer: T} $shared */
            $shared = $this->cache->get($key, $compute);

            if ($shared['builtAtMs'] >= $beganAtMs || $this->nowMs() - $shared['builtAtMs'] <= $seconds * 1000) {
                return $shared['answer'];
            }

            $this->cache->delete($key);
        }

        return $build(null);
    }

    /**
     * What get() would find - null: nothing is kept, nothing is built
     *
     * @param list<string> $generationKeys
     */
    public function peek(string $key, array $generationKeys): mixed
    {
        /** @var mixed $shared */
        $shared = $this->pool->getItem($this->keyNow($key, $generationKeys))->get();

        return is_array($shared) ? $shared['answer'] ?? null : null;
    }

    /**
     * Something the answers are made of was written **and committed**: none built before is given to who asks from now on.
     * Never fails the request that wrote it (the cache's own failures are no exceptions)
     */
    public function changed(string $generationKey): void
    {
        $generation = $this->pool->getItem($generationKey)->set(Uuid::uuid7()->toString())->expiresAfter(self::GENERATION_SECONDS);

        // Twice: a dropped connection is open again by then
        for ($try = 0; $try < 2; $try++) {
            if ($this->pool->save($generation)) {
                return;
            }
        }

        // A full cache stores nothing but still deletes. Without the generation nobody finds what was kept under it - the
        // answers of now, the ones surely outdated. Found at most: one from before that generation, within its age limit
        $forgotten = $this->pool->deleteItem($generationKey);

        $this->logger->warning('The cache did not store that a shared answer changed - an outdated one may be given until its age limit', [
            'generation_key' => $generationKey,
            'old_generation_deleted' => $forgotten,
        ]);
    }

    /**
     * Null: nothing was written for GENERATION_SECONDS
     */
    public function generation(string $generationKey): null|string
    {
        /** @var mixed $generation */
        $generation = $this->pool->getItem($generationKey)->get();

        return is_string($generation) ? $generation : null;
    }

    /**
     * The generations in one read, however many (Redis: MGET)
     *
     * @param list<string> $generationKeys
     */
    private function keyNow(string $key, array $generationKeys): string
    {
        $generations = [];
        /** @var iterable<CacheItemInterface> $items */
        $items = $this->pool->getItems($generationKeys);

        foreach ($items as $item) {
            /** @var mixed $generation */
            $generation = $item->get();

            if (is_string($generation)) {
                $generations[$item->getKey()] = $generation;
            }
        }

        // Always in the same order, whatever the pool answers first
        ksort($generations);

        return implode('.', [$key, ...array_values($generations)]);
    }

    private function nowMs(): int
    {
        return RoundClock::milliseconds($this->clock->now());
    }
}
