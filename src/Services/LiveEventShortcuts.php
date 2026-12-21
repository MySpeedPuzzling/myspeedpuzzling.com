<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetLiveEventCandidates;
use SpeedPuzzling\Web\Results\LiveEventCandidate;
use SpeedPuzzling\Web\Results\LiveEventShortcut;
use SpeedPuzzling\Web\Value\LiveEventShortcutRole;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md): the signed-in player's events of today, each with where
 * a tap leads - for the floating pill on every page (base.html.twig, live_event_pill/_pill.html.twig).
 *
 * Every page view of a signed-in player asks, so the one statement (GetLiveEventCandidates) is cached per player for
 * CACHE_SECONDS - an empty answer too, which is nearly everybody's. The cache holds the candidates around now, never
 * "today": the day is decided here on every call from the clock, so the pill comes at the event's midnight and goes at
 * the next one exactly. What the cache can hold back for up to CACHE_SECONDS: an event changed or deleted meanwhile, an
 * organiser added; joining or leaving an event forgets the player's entry at once (forget()).
 *
 * No instance state: the cache is the pool's (worker mode safe).
 */
readonly final class LiveEventShortcuts
{
    public const int CACHE_SECONDS = 180;
    // Bump when LiveEventCandidate changes shape: an entry of the old shape is then never read
    private const string CACHE_KEY_PREFIX = 'live-events-v1-';

    public function __construct(
        private GetLiveEventCandidates $getLiveEventCandidates,
        private ClockInterface $clock,
        #[Autowire(service: 'live_event_shortcuts_cache')]
        private CacheInterface $cache,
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
        $now = $this->clock->now();
        $shortcuts = [];

        foreach ($this->candidates($playerId) as $candidate) {
            $day = $candidate->days->dayOf($now);

            if ($day === null || self::isOnItsPage($candidate, $routeName, $routeParameters)) {
                continue;
            }

            $shortcut = self::shortcut($candidate, $day);

            if ($shortcut !== null) {
                $shortcuts[] = $shortcut;
            }
        }

        return $shortcuts;
    }

    /**
     * After the player joined or left an event: the next page asks again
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

    private static function shortcut(LiveEventCandidate $candidate, string $day): null|LiveEventShortcut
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

        return new LiveEventShortcut(
            competitionId: $candidate->competitionId,
            name: $candidate->reference->displayName(),
            role: $role,
            route: $route,
            routeParameters: $parameters,
            day: $day,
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
