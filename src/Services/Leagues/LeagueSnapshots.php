<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\League\LeaguePublicHead;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPlace;
use SpeedPuzzling\Web\Services\Standings\PublicStandingSnapshots;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The guests' cache of a public league (leagues PUB, plan "Cache + live", review #34) - the pattern of
 * PublicStandingSnapshots, in its pool `competition_standings_cache` under keys of its own (`league_…`):
 *
 * - `league_gen_{leagueId}` - the league's own generation (random, 1 day); LeagueLiveUpdates::changed() replaces it after
 *   every league write (teams, links, weeks, rules, publish).
 * - Every cached answer is keyed by the league's generation + **each member event's standings generation**
 *   (PublicStandingSnapshots::generation() - bumped by CompetitionStandingsLiveUpdates when a round of a published league
 *   changes: GetCompetitionStandingsPresence::ofRound() counts league rounds) + **the ids of the member events public now**
 *   (from the head, read on every request): a member event turned draft changes the key, so it never stays cached.
 * - Lifetime SNAPSHOT_LIFETIME (60 s): what no generation catches (a participant claim, a player turning private, an
 *   event-wide write of an event without a published standing) heals by then.
 * - The cache failing is no failure: computed without it (a warning).
 *
 * Only guests' answers are cached (the page's table part, the embed, the JSON) - a signed-in viewer's page applies their
 * blocklist and allow list and is rendered for them. No instance state (readonly) - FrankenPHP worker mode needs no reset.
 */
readonly final class LeagueSnapshots
{
    public const int SNAPSHOT_LIFETIME = PublicStandingSnapshots::SNAPSHOT_LIFETIME;
    private const int GENERATION_LIFETIME = 86400;
    private const string VERSION = 'v2';

    public function __construct(
        private CacheInterface $competitionStandingsCache,
        private PublicStandingSnapshots $publicStandingSnapshots,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The guests' HTML of the league's table part in a locale (the page and the `league_table` fragment).
     *
     * @param \Closure(): string $render
     * @param string $variant a ranking shown whole, a part of a league (LeagueShown::cacheKey())
     */
    public function guestHtml(LeaguePublicHead $head, string $locale, \Closure $render, string $variant = ''): string
    {
        return $this->string(sprintf('league_html_%s_%s_%s_%s%s', self::VERSION, $head->id, $locale, $this->key($head), $variant), $render);
    }

    /**
     * The embeddable league's page in a locale and theme - the same for everybody (no viewer).
     *
     * @param \Closure(): string $render
     */
    public function embedHtml(LeaguePublicHead $head, string $locale, string $theme, \Closure $render, string $variant = ''): string
    {
        return $this->string(sprintf('league_embed_%s_%s_%s_%s_%s%s', self::VERSION, $head->id, $locale, $theme, $this->key($head), $variant), $render);
    }

    /**
     * The guest JSON's data (without the per-request URL) - computed once per key, `generatedAtMs` included, so an
     * unchanged league answers the same body (ETag, 304).
     *
     * @param \Closure(): array<string, mixed> $compute
     * @return array<string, mixed>
     */
    public function guestJson(LeaguePublicHead $head, \Closure $compute, string $variant = ''): array
    {
        $data = $this->cached(
            sprintf('league_json_%s_%s_%s_%s%s', self::VERSION, $head->id, $this->translator->getLocale(), $this->key($head), $variant),
            static function (ItemInterface $item) use ($compute): array {
                $item->expiresAfter(self::SNAPSHOT_LIFETIME);

                return $compute();
            },
            $compute,
        );

        if (!is_array($data)) {
            return $compute();
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Everybody's place in a public ranking over time, for the one person whose row is opened - also a signed-in viewer's: it
     * holds nothing of any viewer (RankingReader::places()).
     *
     * @param \Closure(): array<string, RankingPlace> $compute
     *
     * @return array<string, RankingPlace>
     */
    public function places(LeaguePublicHead $head, \Closure $compute): array
    {
        $places = $this->cached(
            sprintf('league_places_%s_%s_%s_%s', self::VERSION, $head->id, $this->translator->getLocale(), $this->key($head)),
            static function (ItemInterface $item) use ($compute): array {
                $item->expiresAfter(self::SNAPSHOT_LIFETIME);

                return $compute();
            },
            $compute,
        );

        if (!is_array($places)) {
            return $compute();
        }

        /** @var array<string, RankingPlace> $places */
        return $places;
    }

    /**
     * Something the league shows changed (called after the commit of a league write): a new league generation.
     */
    public function changed(string $leagueId): void
    {
        try {
            $this->competitionStandingsCache->delete('league_gen_' . strtolower($leagueId));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not start a new generation of a league\'s public answers', [
                'league_id' => $leagueId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * The key part shared by every cached answer: the league's generation, every member event's standings generation,
     * the member events public now.
     */
    public function key(LeaguePublicHead $head): string
    {
        $parts = [$this->generation($head->id)];

        foreach ($head->memberCompetitionIds as $competitionId) {
            $parts[] = $competitionId . ':' . $this->publicStandingSnapshots->generation($competitionId);
        }

        $parts[] = 'public:' . implode(',', $head->publicMemberCompetitionIds);

        // A ranking has no member events: its rounds that count now, and the day its period is checked against
        if ($head->ranking !== null) {
            $parts[] = implode(':', [
                $head->ranking->roundsKey,
                $head->ranking->changedAt?->getTimestamp(),
                $head->ranking->listsKey,
                $this->clock->now()->setTimezone(new \DateTimeZone($head->ranking->timezone))->format('Y-m-d'),
            ]);
        }

        return sha1(implode('|', $parts));
    }

    private function generation(string $leagueId): string
    {
        $generation = $this->cached('league_gen_' . strtolower($leagueId), static function (ItemInterface $item): string {
            $item->expiresAfter(self::GENERATION_LIFETIME);

            return self::newGeneration();
        }, self::newGeneration(...));

        return is_string($generation) && $generation !== '' ? $generation : self::newGeneration();
    }

    /**
     * @param \Closure(): string $render
     */
    private function string(string $key, \Closure $render): string
    {
        $html = $this->cached(
            $key,
            static function (ItemInterface $item) use ($render): string {
                $item->expiresAfter(self::SNAPSHOT_LIFETIME);

                return $render();
            },
            $render,
        );

        return is_string($html) ? $html : $render();
    }

    /**
     * @param callable(ItemInterface): mixed $callback
     * @param callable(): mixed $fallback
     */
    private function cached(string $key, callable $callback, callable $fallback): mixed
    {
        $computing = false;

        try {
            return $this->competitionStandingsCache->get($key, static function (ItemInterface $item) use ($callback, &$computing): mixed {
                $computing = true;

                return $callback($item);
            });
        } catch (\Throwable $exception) {
            // The computation's own failure (a 404) is not the cache's
            if ($computing) {
                throw $exception;
            }

            $this->logger->warning('The league cache failed - computed without it', [
                'key' => $key,
                'exception' => $exception,
            ]);

            return $fallback();
        }
    }

    private static function newGeneration(): string
    {
        return bin2hex(random_bytes(4));
    }
}
