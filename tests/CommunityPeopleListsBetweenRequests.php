<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\After;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * The Community page's person lists come from a shared cache (CommunityPeopleLists). The test pool is in memory and
 * every request's service reset empties it, so a page would always build its lists on the request - never the path
 * most production renders take: an entry an earlier request (or the cron) built, read through the read-time guard.
 * keepTheCommunityPeopleListsBetweenRequests() keeps one kernel (services reset between requests, like a FrankenPHP
 * worker) and gives it a pool on disk of this test alone: the first render builds, every later one reads and guards.
 */
trait CommunityPeopleListsBetweenRequests
{
    /** The pool the kernel was given, emptied after the test */
    private null|FilesystemAdapter $communityPeoplePool = null;

    /**
     * Call right after createClient(), before anything builds CommunityPeopleLists
     */
    private function keepTheCommunityPeopleListsBetweenRequests(KernelBrowser $browser): FilesystemAdapter
    {
        $browser->disableReboot();
        $this->communityPeoplePool = new FilesystemAdapter('community_people_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/community-people-lists');
        // A debug container holds every pool as a TraceableAdapter - the profiler's cache collector takes nothing else
        self::getContainer()->set('community_people_cache', new TraceableAdapter($this->communityPeoplePool));

        return $this->communityPeoplePool;
    }

    #[After]
    protected function emptyTheCommunityPeoplePool(): void
    {
        $this->communityPeoplePool?->clear();
        $this->communityPeoplePool = null;
    }
}
