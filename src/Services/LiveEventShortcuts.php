<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetLiveEventCandidates;
use SpeedPuzzling\Web\Results\LiveEventCandidate;
use SpeedPuzzling\Web\Results\LiveEventShortcut;
use SpeedPuzzling\Web\Value\LiveEventShortcutRole;
use SpeedPuzzling\Web\Value\LiveEventWhen;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md): the signed-in player's events of today, each with where
 * a tap leads - for the floating pill on every page (base.html.twig, live_event_pill/_pill.html.twig).
 *
 * Every page view of a signed-in player asks, so the one statement (GetLiveEventCandidates) is cached per player for
 * CACHE_SECONDS - an empty answer too, which is nearly everybody's. The cache holds the candidates around now, never
 * "today": the day is decided here on every call from the clock, so the pill comes at the event's midnight and goes at
 * the next one exactly. What the cache can hold back for up to CACHE_SECONDS: an event changed or deleted meanwhile, an
 * organiser added; a change of the player's own participant rows (joining, leaving, the organiser's sheet, an import, a
 * join link, the venue's check-in) forgets their entry once it is committed (LiveEventShortcutChanges +
 * ForgetLiveEventShortcutsMiddleware).
 *
 * Fail-open: the pill is a convenience on every page - a cache that cannot be reached or a row that cannot be read
 * logs a warning and shows no pill, never an error page.
 *
 * No instance state: the cache is the pool's (worker mode safe).
 */
readonly final class LiveEventShortcuts
{
    public const int CACHE_SECONDS = 180;
    // Bump when LiveEventCandidate changes shape: an entry of the old shape is then never read
    private const string CACHE_KEY_PREFIX = 'live-events-v2-';

    public function __construct(
        private GetLiveEventCandidates $getLiveEventCandidates,
        private ClockInterface $clock,
        #[Autowire(service: 'live_event_shortcuts_cache')]
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The player's events of today, not counting the one whose page this is (an organiser page, the compete page, its
     * round results… - $routeName + $routeParameters of the current request)
     *
     * @param array<string, mixed> $routeParameters
     *
     * @return list<LiveEventShortcut>
     */
    public function forPlayer(string $playerId, null|string $routeName = null, array $routeParameters = []): array
    {
        // The whole answer fails open - reading (Redis, the statement) and deciding (a zone, a cached candidate of an
        // older shape): a pill must never break a page
        try {
            return $this->shortcutsOf($this->candidates($playerId), $routeName, $routeParameters);
        } catch (Throwable $exception) {
            $this->logger->warning('"Your event is live" could not read the player\'s events - no pill shown', [
                'exception' => $exception,
                'player_id' => $playerId,
            ]);

            return [];
        }
    }

    /**
     * @param list<LiveEventCandidate> $candidates
     * @param array<string, mixed> $routeParameters
     * @return list<LiveEventShortcut>
     */
    private function shortcutsOf(array $candidates, null|string $routeName, array $routeParameters): array
    {
        $now = $this->clock->now();
        $shortcuts = [];

        foreach ($candidates as $candidate) {
            $day = $candidate->days->dayOf($now);

            if ($day === null || self::isOnItsPage($candidate, $routeName, $routeParameters)) {
                continue;
            }

            $shortcut = self::shortcut($candidate, $day, $now);

            if ($shortcut !== null) {
                $shortcuts[] = $shortcut;
            }
        }

        return $shortcuts;
    }

    /**
     * After the player's participant rows changed (committed): the next page asks again
     */
    public function forget(string $playerId): void
    {
        $this->cache->delete(self::CACHE_KEY_PREFIX . strtolower($playerId));
    }

    /**
     * @return list<LiveEventCandidate>
     */
    private function candidates(string $playerId): array
    {
        /** @var list<LiveEventCandidate> $candidates */
        $candidates = $this->cache->get(self::CACHE_KEY_PREFIX . strtolower($playerId), function (ItemInterface $item) use ($playerId): array {
            $item->expiresAfter(self::CACHE_SECONDS);

            return $this->getLiveEventCandidates->forPlayer($playerId, $this->clock->now());
        });

        return $candidates;
    }

    private static function shortcut(LiveEventCandidate $candidate, string $day, DateTimeImmutable $now): null|LiveEventShortcut
    {
        [$role, $route, $parameters] = match (true) {
            $candidate->isOrganiser && $candidate->isOnline => [LiveEventShortcutRole::OnlineOrganiser, 'online_links', ['competitionId' => $candidate->competitionId]],
            $candidate->isOrganiser => [LiveEventShortcutRole::Organiser, 'manage_competition', ['competitionId' => $candidate->competitionId]],
            $candidate->competeToken !== null => [LiveEventShortcutRole::Competitor, 'compete_page', ['token' => $candidate->competeToken]],
            default => [LiveEventShortcutRole::Attendee, $candidate->reference->routeName(), $candidate->reference->routeParameters()],
        };

        // An event without the slugs its page needs has no public page to lead to
        if ($route === null) {
            return null;
        }

        $windows = LiveEventWhen::windowsOn($candidate->roundTimes, $now);

        return new LiveEventShortcut(
            competitionId: $candidate->competitionId,
            name: $candidate->reference->displayName(),
            role: $role,
            route: $route,
            routeParameters: $parameters,
            day: $day,
            windows: $windows,
            when: LiveEventWhen::of($windows, $now->getTimestamp()),
            zone: $candidate->roundTimes[0]->zone ?? 'UTC',
        );
    }

    /**
     * A page of the event itself: its public pages (event or edition, round results, photos, studio…), every organiser
     * page (by its id or a round's), the personal competition page, the join link and its organisation's venue
     *
     * @param array<string, mixed> $parameters
     */
    public static function isOnItsPage(LiveEventCandidate $candidate, null|string $routeName, array $parameters): bool
    {
        if ($routeName === null) {
            return false;
        }

        // A localized route's name carries its locale (`event_detail.en`)
        $route = preg_replace('/\.[a-z]{2}$/', '', $routeName) ?? $routeName;
        $value = static fn (string $name): null|string => isset($parameters[$name]) && is_string($parameters[$name]) ? $parameters[$name] : null;

        foreach (['competitionId', 'roundId'] as $name) {
            $id = $value($name);

            if ($id !== null && (strtolower($id) === $candidate->competitionId || in_array(strtolower($id), $candidate->roundIds, true))) {
                return true;
            }
        }

        // "Puzzles people bring" (event_collection, event_collection_add)
        $collectionId = $value('collectionId');

        if ($collectionId !== null && in_array(strtolower($collectionId), $candidate->eventCollectionIds, true)) {
            return true;
        }

        $token = $value('token');

        if ($token !== null && ($token === $candidate->competeToken || $token === $candidate->joinToken)) {
            return true;
        }

        $slug = $value('slug');
        $reference = $candidate->reference;

        if (str_starts_with($route, 'event_') && $reference->seriesName === null && $slug !== null && $slug === $reference->slug) {
            return true;
        }

        if (str_starts_with($route, 'edition_') && $value('seriesSlug') === $reference->seriesSlug && $value('editionSlug') === $reference->slug && $reference->slug !== null) {
            return true;
        }

        return str_starts_with($route, 'online_venue') && $slug !== null && $slug === $candidate->venueSlug;
    }
}
