<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A cache whose backend cannot be reached (a Redis outage): every call throws - both faces of a Symfony pool
 */
final class ThrowingCache implements CacheInterface, CacheItemPoolInterface
{
    /**
     * @param array<mixed>|null $metadata
     */
    public function get(string $key, callable $callback, null|float $beta = null, null|array &$metadata = null): mixed
    {
        throw new RuntimeException('Connection refused');
    }

    public function delete(string $key): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function getItem(string $key): CacheItemInterface
    {
        throw new RuntimeException('Connection refused');
    }

    /**
     * @param array<string> $keys
     *
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        throw new RuntimeException('Connection refused');
    }

    public function hasItem(string $key): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function clear(): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function deleteItem(string $key): bool
    {
        throw new RuntimeException('Connection refused');
    }

    /**
     * @param array<string> $keys
     */
    public function deleteItems(array $keys): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function save(CacheItemInterface $item): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        throw new RuntimeException('Connection refused');
    }

    public function commit(): bool
    {
        throw new RuntimeException('Connection refused');
    }
}
