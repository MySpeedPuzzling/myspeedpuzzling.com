<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Community;

use DateTimeImmutable;
use LogicException;
use Psr\Cache\CacheItemPoolInterface;
use SpeedPuzzling\Web\Query\GetCommunityListedPlayers;
use SpeedPuzzling\Web\Query\GetCommunityScopeStats;
use SpeedPuzzling\Web\Query\GetMostActivePeople;
use SpeedPuzzling\Web\Query\GetSpotlightPeople;
use SpeedPuzzling\Web\Results\MostActivePeople;
use SpeedPuzzling\Web\Results\SpotlightPeople;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Value\CommunityScope;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Community page's person lists - Most active (GetMostActivePeople) and People (GetSpotlightPeople) - from a shared
 * cache (docs/features/home-feed/phase-1-community.md "Caching"). Both statements join every counted player with the
 * player table (production 2026-12-09, world: 19 ms and 9.5 ms of a 55 ms page), yet their numbers change only when
 * the community stats cron runs.
 *
 * - One entry per list and scope in `community_people_cache` (cache.app, Redis): the statement's rows with SPARE_ROWS
 *   more per list, and the cron run they were counted in (`computed_at`). The cron overwrites every scope's entries
 *   right after it committed (refresh()); a missing entry is built on the request.
 * - Every render passes a read-time guard, one statement by primary key (GetCommunityListedPlayers): a cached person
 *   is listed only while still public, in the scope's country and not hidden, with their name, code, country and
 *   avatar as they are now. The same statement reads the run the database holds now: an entry of another run is
 *   rebuilt on the spot, so the lists are never older than the numbers next to them.
 * - The ranks close up over whoever the guard left out (RANK / ROW_NUMBER as in the statements). When it left a list
 *   short and more people may follow, the page reads the live statement instead.
 * - A viewer who hides somebody never touches the cache: their lists are the live statements, filtered inside each
 *   ranked list as before. So an entry never depends on who asked, and guests and signed-in viewers share it.
 *
 * Holds no state between calls (worker mode).
 *
 * @phpstan-import-type MostActiveRow from GetMostActivePeople
 * @phpstan-import-type SpotlightRow from GetSpotlightPeople
 */
readonly final class CommunityPeopleLists
{
    /** v1: the rows of GetMostActivePeople::rows() / GetSpotlightPeople::rows() as of 2026-12-09 - bump with their columns */
    public const string KEY_PREFIX = 'community_people_v1_';

    /**
     * The cron overwrites the entries every 15 minutes; an hour keeps a skipped run from making visitors compute, and
     * the guard rebuilds an entry of an older run anyway
     */
    public const int LIFETIME_SECONDS = 3600;

    /** Rows kept per list beyond those shown, for the people the guard leaves out */
    public const int SPARE_ROWS = 5;

    private const string MOST_ACTIVE = 'most_active';
    private const string SPOTLIGHT = 'spotlight';

    public function __construct(
        private GetMostActivePeople $getMostActivePeople,
        private GetSpotlightPeople $getSpotlightPeople,
        private GetCommunityListedPlayers $getCommunityListedPlayers,
        private GetCommunityScopeStats $getCommunityScopeStats,
        private HiddenPlayers $hiddenPlayers,
        #[Autowire(service: 'community_people_cache')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public static function key(string $list, CommunityScope $scope): string
    {
        return self::KEY_PREFIX . $list . '_' . $scope->key();
    }

    public function mostActive(CommunityScope $scope): MostActivePeople
    {
        if ($this->hiddenPlayers->ids() !== []) {
            return $this->getMostActivePeople->forScope($scope);
        }

        $shown = GetMostActivePeople::LIMIT;
        $entry = $this->read(self::key(self::MOST_ACTIVE, $scope));
        // Equal results and pieces share a rank (GetMostActivePeople)
        $tie = static fn (array $row): string => self::text($row['puzzles'] ?? null) . '|' . self::text($row['pieces'] ?? null);

        if ($entry !== null) {
            $listed = $this->getCommunityListedPlayers->stillListed($scope, self::playerIds($entry['rows']));

            if ($listed['computedAt'] === $entry['computedAt']) {
                $rows = self::guarded($entry['rows'], $listed['players'], static fn (array $row): bool => true);
                $lists = self::firstRows($rows, 'period', $shown, $tie);

                if (self::isShort($entry['rows'], $lists, 'period', $shown)) {
                    return $this->getMostActivePeople->forScope($scope);
                }

                /** @var list<MostActiveRow> $lists */
                return GetMostActivePeople::hydrate($lists);
            }
        }

        // Read just now: every person in it may be listed as it is
        $lists = self::firstRows($this->buildMostActive($scope)['rows'], 'period', $shown, $tie);

        /** @var list<MostActiveRow> $lists */
        return GetMostActivePeople::hydrate($lists);
    }

    public function spotlight(CommunityScope $scope): SpotlightPeople
    {
        if ($this->hiddenPlayers->ids() !== []) {
            return $this->getSpotlightPeople->forScope($scope);
        }

        $shown = GetSpotlightPeople::LIMIT;
        $entry = $this->read(self::key(self::SPOTLIGHT, $scope));
        // Most followed share a rank on equal followers; New faces are numbered (GetSpotlightPeople)
        $tie = static fn (array $row): null|string => ($row['list'] ?? null) === SpotlightPeople::MOST_FOLLOWED ? self::text($row['favorites_count'] ?? null) : null;

        if ($entry !== null) {
            $listed = $this->getCommunityListedPlayers->stillListed($scope, self::playerIds($entry['rows']));

            if ($listed['computedAt'] === $entry['computedAt']) {
                $newSince = $this->getSpotlightPeople->newFacesSince();
                // A new face stays new for NEW_FACES_DAYS by the clock of the render, not of the entry
                $stillNew = static fn (array $row): bool => ($row['list'] ?? null) !== SpotlightPeople::NEW_FACES
                    || new DateTimeImmutable(self::text($row['registered_at'] ?? null)) >= $newSince;
                $rows = self::guarded($entry['rows'], $listed['players'], $stillNew);
                $lists = self::firstRows($rows, 'list', $shown, $tie);

                if (self::isShort($entry['rows'], $lists, 'list', $shown)) {
                    return $this->getSpotlightPeople->forScope($scope);
                }

                /** @var list<SpotlightRow> $lists */
                return GetSpotlightPeople::hydrate($lists);
            }
        }

        $lists = self::firstRows($this->buildSpotlight($scope)['rows'], 'list', $shown, $tie);

        /** @var list<SpotlightRow> $lists */
        return GetSpotlightPeople::hydrate($lists);
    }

    /**
     * Rebuilds the entries of the world and of every country with a registered player - the community stats cron,
     * right after its run committed (RefreshCommunityPeopleListsHandler).
     *
     * @return int the scopes refreshed
     */
    public function refresh(): int
    {
        $scopes = [CommunityScope::world()];

        foreach ($this->getCommunityScopeStats->countries() as $statistics) {
            $country = $statistics->country();

            if ($country !== null) {
                $scopes[] = CommunityScope::country($country);
            }
        }

        foreach ($scopes as $scope) {
            $this->buildMostActive($scope);
            $this->buildSpotlight($scope);
        }

        return count($scopes);
    }

    /**
     * @return array{computedAt: null|string, rows: list<MostActiveRow>}
     */
    private function buildMostActive(CommunityScope $scope): array
    {
        $this->assertNobodyHidden();
        $fresh = $this->getMostActivePeople->rows($scope, GetMostActivePeople::LIMIT + self::SPARE_ROWS);
        $this->write(self::key(self::MOST_ACTIVE, $scope), $fresh);

        return $fresh;
    }

    /**
     * @return array{computedAt: null|string, rows: list<SpotlightRow>}
     */
    private function buildSpotlight(CommunityScope $scope): array
    {
        $this->assertNobodyHidden();
        $fresh = $this->getSpotlightPeople->rows($scope, GetSpotlightPeople::LIMIT + self::SPARE_ROWS);
        $this->write(self::key(self::SPOTLIGHT, $scope), $fresh);

        return $fresh;
    }

    /**
     * An entry is shared by everybody: it must never be built with somebody's blocks filtered out.
     */
    private function assertNobodyHidden(): void
    {
        if ($this->hiddenPlayers->ids() !== []) {
            throw new LogicException('The shared Community lists are built only for a viewer who hides nobody.');
        }
    }

    /**
     * @return null|array{computedAt: string, rows: list<array<string, mixed>>}
     */
    private function read(string $key): null|array
    {
        $item = $this->cache->getItem($key);

        if ($item->isHit() === false) {
            return null;
        }

        $entry = $item->get();

        if (!is_array($entry) || !is_string($entry['computedAt'] ?? null) || !is_array($entry['rows'] ?? null)) {
            return null;
        }

        /** @var array{computedAt: string, rows: list<array<string, mixed>>} $entry */
        return $entry;
    }

    /**
     * Nothing is kept before the cron's first run or for a scope whose lists are empty - those read live (and cheap);
     * an entry of an earlier run with people in it goes, or every render would check it and read live after all.
     *
     * @param array{computedAt: null|string, rows: list<array<string, mixed>>} $entry
     */
    private function write(string $key, array $entry): void
    {
        if ($entry['computedAt'] === null) {
            $this->cache->deleteItem($key);

            return;
        }

        $item = $this->cache->getItem($key);
        $item->set($entry);
        $item->expiresAfter(self::LIFETIME_SECONDS);
        $this->cache->save($item);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function playerIds(array $rows): array
    {
        return array_values(array_unique(array_map(static fn (array $row): string => self::text($row['player_id'] ?? null), $rows)));
    }

    /**
     * The cached rows the guard lets through, with each person's identity as it is now.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, array{player_code: string, player_name: null|string, player_country: null|string, player_avatar: null|string}> $listed
     * @param callable(array<string, mixed>): bool $keep
     * @return list<array<string, mixed>>
     */
    private static function guarded(array $rows, array $listed, callable $keep): array
    {
        $guarded = [];

        foreach ($rows as $row) {
            $identity = $listed[self::text($row['player_id'] ?? null)] ?? null;

            if ($identity === null || $keep($row) === false) {
                continue;
            }

            $guarded[] = array_replace($row, $identity);
        }

        return $guarded;
    }

    /**
     * The first `$shown` rows of every list (rows come ordered by list, then position), ranked among themselves: a row
     * with the same tie value as the row above shares its rank (RANK), every other row's rank is its position; a null
     * tie numbers the rows (ROW_NUMBER).
     *
     * @param list<array<string, mixed>> $rows
     * @param callable(array<string, mixed>): (null|string) $tie
     * @return list<array<string, mixed>>
     */
    private static function firstRows(array $rows, string $groupColumn, int $shown, callable $tie): array
    {
        $kept = [];
        $position = [];
        $previous = [];

        foreach ($rows as $row) {
            $group = self::text($row[$groupColumn] ?? null);
            $position[$group] = ($position[$group] ?? 0) + 1;

            if ($position[$group] > $shown) {
                continue;
            }

            $tieValue = $tie($row);
            $rank = $position[$group];

            if ($tieValue !== null && isset($previous[$group]) && $previous[$group]['tie'] === $tieValue) {
                $rank = $previous[$group]['rank'];
            }

            $previous[$group] = ['tie' => $tieValue, 'rank' => $rank];
            $row['list_rank'] = $rank;
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * Did the guard leave a list with fewer rows than shown while the entry held every row it could (more people may
     * follow beyond it)? A list the entry held only partly was complete - fewer people have any.
     *
     * @param list<array<string, mixed>> $cachedRows
     * @param list<array<string, mixed>> $shownRows
     */
    private static function isShort(array $cachedRows, array $shownRows, string $groupColumn, int $shown): bool
    {
        $cached = array_count_values(array_map(static fn (array $row): string => self::text($row[$groupColumn] ?? null), $cachedRows));
        $kept = array_count_values(array_map(static fn (array $row): string => self::text($row[$groupColumn] ?? null), $shownRows));

        foreach ($cached as $group => $count) {
            if ($count >= $shown + self::SPARE_ROWS && ($kept[$group] ?? 0) < $shown) {
                return true;
            }
        }

        return false;
    }

    /**
     * A database value of a cached row as text (ids, numbers, dates).
     */
    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
