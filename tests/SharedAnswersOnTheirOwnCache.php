<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * For a test: the event's shared answers (SharedAnswers - the people of an event, the live board, the lounge, the stage)
 * in a cache of the test's own - in memory, on the container's clock, empty when the test begins. Call it right after
 * bootKernel(), before any service that reads them is built.
 *
 * The test environment's `cache.app` is on disk (config/packages/test/cache.php) and outlives a test: an answer an
 * earlier test of the same ParaTest worker built from its rows - rolled back since - stays there for its seconds of the
 * real time, and SharedAnswers' own age limit never ends it, the container's clock standing still in every test. The next
 * test reading the same event within those seconds got the earlier one's people (CI, 2026-12-25: StageGuestHandlersTest
 * found somebody solving "not entered in the round", so shown on the stage). The same family: OnlineAccessLightOnItsOwnCache.
 */
trait SharedAnswersOnTheirOwnCache
{
    private static function giveSharedAnswersTheirOwnCache(): void
    {
        $container = self::getContainer();
        $cache = new ArrayAdapter(clock: $container->get(ClockInterface::class));

        $container->set(SharedAnswers::class, new SharedAnswers(
            $cache,
            $cache,
            $container->get(ClockInterface::class),
            $container->get(LoggerInterface::class),
        ));
    }
}
