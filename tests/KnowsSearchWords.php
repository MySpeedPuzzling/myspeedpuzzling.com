<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Query\GetSearchWords;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\SearchWords;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The search's word list as it stands now, for every request of this kernel (`disableReboot()` first): in the application a
 * list is there from the second empty search on, and the pool is emptied between a test's requests.
 */
trait KnowsSearchWords
{
    private static function buildSearchWords(): void
    {
        $container = self::getContainer();
        $afterResponse = new AfterResponse(new NullLogger());
        $searchWords = new SearchWords(new ArrayAdapter(), $container->get(GetSearchWords::class), $afterResponse, $container->get(ClockInterface::class), new NullLogger());
        $searchWords->list();
        $afterResponse->run();

        $container->set(SearchWords::class, $searchWords);
    }
}
