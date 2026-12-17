<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Closure;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * A lock store where the first lock asked for is held by another request - which does its work and lets go: what two
 * requests at the same moment look like to the second one, in one process and without a real wait.
 */
final class BusyOnceLockStore implements PersistingStoreInterface
{
    public bool $wasBusy = false;

    /**
     * @param Closure(): mixed $workOfTheOther
     */
    public function __construct(
        private readonly PersistingStoreInterface $inner,
        private readonly Closure $workOfTheOther,
    ) {
    }

    public function save(Key $key): void
    {
        if ($this->wasBusy === false) {
            $this->wasBusy = true;
            ($this->workOfTheOther)();

            throw new LockConflictedException();
        }

        $this->inner->save($key);
    }

    public function delete(Key $key): void
    {
        $this->inner->delete($key);
    }

    public function exists(Key $key): bool
    {
        return $this->inner->exists($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->inner->putOffExpiration($key, $ttl);
    }
}
