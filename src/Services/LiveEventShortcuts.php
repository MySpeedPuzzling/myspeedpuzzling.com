<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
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
 * the next one exactly - or, when a round is still live then, when its window ends (LiveEventWhen::windowsOn()). What the cache can hold back for up to CACHE_SECONDS: an event changed or deleted meanwhile, an
 * organiser added; a change of the player's own participant rows (joining, leaving, the organiser's sheet, an import, a
 * join link, the venue's check-in) forgets their entry once it is committed (LiveEventShortcutChanges +
 * ForgetLiveEventShortcutsMiddleware).
 *
 * Fail-open: the pill is a convenience on every page - a cache that cannot be reached or a row that cannot be read
 * shows no pill, never an error page. It is logged as a warning (= a Sentry issue) once a minute per worker, the rest of
 * that minute as info: a Redis outage would otherwise send one warning per signed-in page view and use up Sentry's
 * events. The one piece of instance state, deliberately kept across requests (not ResetInterface): when this worker
 * last warned - no player's data.
 */
final class LiveEventShortcuts
{
    public const int CACHE_SECONDS = 180;
    public const int WARN_EVERY_SECONDS = 60;
    // Bump when LiveEventCandidate changes shape: an entry of the old shape is then never read
    private const string CACHE_KEY_PREFIX = 'live-events-v2-';

    private null|int $warnedAt = null;

    public function __construct(
        readonly private GetLiveEventCandidates $getLiveEventCandidates,
        readonly private ClockInterface $clock,
        #[Autowire(service: 'live_event_shortcuts_cache')]
        readonly private CacheInterface&CacheItemPoolInterface $cache,
        readonly private LoggerInterface $logger,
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
            $now = $this->clock->now()->getTimestamp();
            $warn = $this->warnedAt === null || $now - $this->warnedAt >= self::WARN_EVERY_SECONDS;

            if ($warn) {
                $this->warnedAt = $now;
            }

            $this->logger->log($warn ? 'warning' : 'info', '"Your event is live" could not read the player\'s events - no pill shown', [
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
            if (self::isOnItsPage($candidate, $routeName, $routeParameters)) {
                continue;
            }

            // Today's windows include a round of yesterday still live past midnight: on a day of no round it alone
            // makes the event day - until it ends
            $windows = LiveEventWhen::windowsOn($candidate->roundTimes, $now);
            $day = $candidate->days->dayOf($now);
            $dayEnd = $candidate->days->dayEndOf($now);

            if ($day === null) {
                if ($windows === []) {
                    continue;
                }

                $day = $now->format('Y-m-d');
            }

            $ends = array_map(static fn (array $window): int => $window[1], $windows);
            $shortcut = self::shortcut($candidate, $day, $now, $windows, max([$dayEnd ?? 0, ...$ends]));

            if ($shortcut !== null) {
                $shortcuts[] = $shortcut;
            }
        }

        return $shortcuts;
    }

    /**
     * After these players' participant rows changed (committed): their next page asks again. One round trip for all;
     * false when the pool could not delete them (they run out within CACHE_SECONDS)
     *
     * @param list<string> $playerIds
     */
    public function forget(array $playerIds): bool
    {
        if ($playerIds === []) {
            return true;
        }

        return $this->cache->deleteItems(array_map(static fn (string $playerId): string => self::CACHE_KEY_PREFIX . strtolower($playerId), $playerIds));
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

    /**
     * @param list<array{0: int, 1: int}> $windows
     */
    private static function shortcut(LiveEventCandidate $candidate, string $day, DateTimeImmutable $now, array $windows, int $goneAt): null|LiveEventShortcut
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

        // "starts at 18:30" is said in the zone of the round that starts then, not the event's first round's
        $startZones = [];

        foreach ($candidate->roundTimes as $round) {
            $startZones[$round->startsAt] ??= $round->zone;
        }

        return new LiveEventShortcut(
            competitionId: $candidate->competitionId,
            name: $candidate->reference->displayName(),
            role: $role,
            route: $route,
            routeParameters: $parameters,
            day: $day,
            windows: $windows,
            when: LiveEventWhen::of($windows, $now->getTimestamp()),
            startZones: $startZones,
            goneAt: $goneAt > 0 ? $goneAt : null,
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
