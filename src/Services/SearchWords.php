<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateInterval;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetSearchWords;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Value\SearchWordList;
use SpeedPuzzling\Web\Value\SearchWordsSnapshot;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * The search's word list, shared by all requests (docs/features/site-search.md, "Typing mistakes"): one entry in the pool
 * `search_words_cache`. Building it reads the whole catalogue, so nobody ever waits for it: a list older than
 * FRESH_SECONDS is used once more and built again after the response, a missing one is null - the search says "nothing
 * found" as it would without the list - and is there for the next one.
 *
 * An old list may still hold a word of a puzzle hidden since: a repair is shown only when the normal search, with its
 * own rules, finds something by it. No state between calls (worker mode).
 */
readonly final class SearchWords
{
    public const int FRESH_SECONDS = 900;

    private const int LIFETIME_SECONDS = 86400;

    /** One build at a time, and one try a minute when it fails - told once an hour (each warning is a Sentry event) */
    private const int BUILDING_SECONDS = 60;
    private const int FAILURE_TOLD_SECONDS = 3600;

    private const string KEY = 'search_words_v1_' . SearchText::VERSION;
    private const string KEY_BUILDING = 'search_words_building';
    private const string KEY_FAILURE_TOLD = 'search_words_failure_told';

    public function __construct(
        #[Autowire(service: 'search_words_cache')]
        private CacheItemPoolInterface $cache,
        private GetSearchWords $getSearchWords,
        private AfterResponse $afterResponse,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function list(): null|SearchWordList
    {
        try {
            $snapshot = $this->cache->getItem(self::KEY)->get();
        } catch (Throwable $exception) {
            $this->logger->info('The search word list could not be read', ['exception' => $exception]);

            return null;
        }

        $snapshot = $snapshot instanceof SearchWordsSnapshot ? $snapshot : null;

        if ($snapshot === null || $snapshot->builtAt <= $this->clock->now()->sub(new DateInterval('PT' . self::FRESH_SECONDS . 'S'))) {
            $this->afterResponse->defer($this->build(...));
        }

        return $snapshot?->words;
    }

    /**
     * Two requests at the same instant may both build: twice the work, the same list.
     */
    private function build(): void
    {
        $building = $this->cache->getItem(self::KEY_BUILDING);

        if ($building->isHit()) {
            return;
        }

        $this->cache->save($building->set(true)->expiresAfter(self::BUILDING_SECONDS));

        try {
            $snapshot = new SearchWordsSnapshot($this->getSearchWords->all(), $this->clock->now());
        } catch (Throwable $exception) {
            $this->tellFailure($exception);

            return;
        }

        $this->cache->save($this->cache->getItem(self::KEY)->set($snapshot)->expiresAfter(self::LIFETIME_SECONDS));
    }

    /**
     * Without a list no search is repaired, and nobody would notice
     */
    private function tellFailure(Throwable $exception): void
    {
        $told = $this->cache->getItem(self::KEY_FAILURE_TOLD);

        if ($told->isHit()) {
            return;
        }

        $this->cache->save($told->set(true)->expiresAfter(self::FAILURE_TOLD_SECONDS));
        $this->logger->warning('The search word list could not be built', ['exception' => $exception]);
    }
}
