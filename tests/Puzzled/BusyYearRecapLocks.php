<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Puzzled;

use SpeedPuzzling\Web\Services\Puzzled\YearRecapLocks;

/**
 * Somebody else always holds the community lock; waiting for it returns at once (counted).
 */
final class BusyYearRecapLocks extends YearRecapLocks
{
    public int $waited = 0;

    public function tryLockCommunity(int $year): bool
    {
        return false;
    }

    public function lockCommunity(int $year): void
    {
        $this->waited++;
    }
}
