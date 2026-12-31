<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Somebody who has sent as much as they may: the next one is refused.
 */
trait UsedUpLimits
{
    private function useUp(string $limiterId, string $key): void
    {
        $factory = self::getContainer()->get($limiterId);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

        $limiter = $factory->create($key);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
    }
}
