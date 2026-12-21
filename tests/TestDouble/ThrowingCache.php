<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A cache whose backend cannot be reached (a Redis outage): every call throws
 */
final class ThrowingCache implements CacheInterface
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
}
