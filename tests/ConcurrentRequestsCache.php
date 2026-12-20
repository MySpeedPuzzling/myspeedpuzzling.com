<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Closure;
use Fiber;
use LogicException;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A shared cache with several requests at once, each a Fiber, in an order the test decides - no real waits. get() does
 * what Symfony's LockRegistry does on the site (it is off on the command line, so the plain pool never shows it): whoever
 * misses a key somebody is building waits, and then takes **what that one stored**.
 *
 * `$at` is called at every moment another request may come in between: `read` (a key was looked up), `built` (an answer is
 * worked out, not stored yet), `saved`, `deleted`, `waiting` (for the one building the key). Suspend the Fiber there, or
 * run another request.
 */
final class ConcurrentRequestsCache implements AdapterInterface, CacheInterface, ResetInterface
{
    /** @var null|Closure(string, string): void */
    public null|Closure $at = null;

    /** False: nobody waits for anybody - answers built within another one, or on two servers */
    public bool $locks = true;

    /** A full or a lost cache: so many writes to come are refused (PHP_INT_MAX: all) */
    public int $refusedSaves = 0;

    /** False: a lost cache - it does not delete either */
    public bool $deletes = true;

    /** @var list<list<string>> */
    private array $multiReads = [];

    private readonly ArrayAdapter $pool;

    /** @var array<string, int> key => who builds it */
    private array $building = [];

    public function __construct()
    {
        $this->pool = new ArrayAdapter();
    }

    /**
     * @param null|array<string, mixed> $metadata
     */
    public function get(string $key, callable $callback, null|float $beta = null, null|array &$metadata = null): mixed
    {
        $item = $this->pool->getItem($key);
        $this->at('read', $key);

        if ($item->isHit() && $beta !== INF) {
            return $item->get();
        }

        $me = Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent());

        while (true) {
            // As LockRegistry: who builds something already never waits for another key
            if (!$this->locks || !isset($this->building[$key]) || in_array($me, $this->building, true)) {
                $mine = !isset($this->building[$key]);
                $this->building[$key] ??= $me;

                try {
                    /** @var bool $save the callback may say no */
                    $save = true;
                    $item = $this->pool->getItem($key);
                    $value = $callback($item, $save);
                    $this->at('built', $key);

                    if ($save) {
                        $this->store($item->set($value));
                    }
                } finally {
                    if ($mine) {
                        unset($this->building[$key]);
                    }
                }

                $this->at('saved', $key);

                return $value;
            }

            for ($waited = 0; isset($this->building[$key]); $waited++) {
                // A test whose order lets nobody finish fails - it never hangs
                if ($waited > 1000) {
                    throw new LogicException('Nobody finishes building ' . $key);
                }

                $this->at('waiting', $key);
            }

            $item = $this->pool->getItem($key);

            if ($item->isHit() && $beta !== INF) {
                return $item->get();
            }
        }
    }

    /**
     * @return list<list<string>> the keys of every getItems() since this was asked last
     */
    public function multiReads(): array
    {
        $reads = $this->multiReads;
        $this->multiReads = [];

        return $reads;
    }

    public function isBuilding(): bool
    {
        return $this->building !== [];
    }

    public function delete(string $key): bool
    {
        return $this->deleteItem($key);
    }

    public function getItem(mixed $key): CacheItem
    {
        $item = $this->pool->getItem($key);
        $this->at('read', (string) $key);

        return $item;
    }

    /**
     * @return iterable<string, CacheItem>
     */
    public function getItems(array $keys = []): iterable
    {
        $items = iterator_to_array($this->pool->getItems($keys));
        $this->multiReads[] = array_map(strval(...), array_values($keys));
        $this->at('read', implode(' ', $keys));

        return $items;
    }

    public function hasItem(string $key): bool
    {
        return $this->pool->hasItem($key);
    }

    public function clear(string $prefix = ''): bool
    {
        return $this->pool->clear($prefix);
    }

    public function deleteItem(string $key): bool
    {
        $deleted = $this->deletes && $this->pool->deleteItem($key);
        $this->at('deleted', $key);

        return $deleted;
    }

    public function deleteItems(array $keys): bool
    {
        return $this->pool->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        $saved = $this->store($item);
        $this->at('saved', $item->getKey());

        return $saved;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }

    /**
     * The kernel is booted anew between two requests of a test - the cache of the site stays
     */
    public function reset(): void
    {
    }

    private function store(CacheItemInterface $item): bool
    {
        if ($this->refusedSaves > 0) {
            $this->refusedSaves--;

            return false;
        }

        return $this->pool->save($item);
    }

    private function at(string $moment, string $key): void
    {
        ($this->at)?->__invoke($moment, $key);
    }
}
