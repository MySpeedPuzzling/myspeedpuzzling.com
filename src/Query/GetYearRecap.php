<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourChip;
use SpeedPuzzling\Web\Results\Puzzled\RecapColours;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourTile;
use SpeedPuzzling\Web\Results\Puzzled\RecapCommunity;
use SpeedPuzzling\Web\Results\Puzzled\RecapCoPuzzler;
use SpeedPuzzling\Web\Results\Puzzled\RecapEvent;
use SpeedPuzzling\Web\Results\Puzzled\RecapPersonalityReason;
use SpeedPuzzling\Web\Results\Puzzled\RecapPodiumPuzzle;
use SpeedPuzzling\Web\Results\Puzzled\RecapPuzzle;
use SpeedPuzzling\Web\Results\Puzzled\RecapPuzzleOnDay;
use SpeedPuzzling\Web\Results\Puzzled\RecapSpeed;
use SpeedPuzzling\Web\Results\Puzzled\RecapStreak;
use SpeedPuzzling\Web\Results\Puzzled\RecapTheme;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\Puzzled\PersonalityCalculator;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * A player's "Puzzled" year for its owner's story (docs/features/puzzled-2026.md): the stored payload of
 * player_year_recap and the community snapshot, resolved at read time for the current viewer (the owner, or an admin's
 * preview):
 *
 * - puzzles: names, brands, pictures - a deleted, merged-away or secret puzzle is left out, a secret picture has no image;
 * - the colour mosaic: a secret puzzle or picture is left out entirely - not even its colour;
 * - co-puzzlers: players the viewer hides are left out (HiddenPlayers); a private player the viewer may not see is
 *   masked - the row carries the number of shared solves only (PrivateProfileAccess), up to 5 rows; on the owner's
 *   public page (`$publicPage`, read for a visitor) also every player the OWNER blocked - their own story never names
 *   them, so the page they share does not either;
 * - events: only publicly visible ones (IsCompetitionPubliclyVisible - no draft, nothing unapproved);
 * - the personality and "about 1 in N" against the community snapshot (PersonalityCalculator), its reason from the
 *   stored `habitCounts` (only a count above 0); an older payload's habit of a dropped personality is never asked for;
 * - "more puzzles than N %": only from 50 % and when the owner did not opt out of rankings;
 * - the streak: never when the owner turned streaks off - also for a recap stored before (a frozen year is never
 *   recomputed).
 *
 * `forCommunity()`: the community's year alone, for a guest's story (no owner, no player fact - the snapshot holds
 * ids and numbers of nobody in particular; its podium puzzles are resolved like any other).
 *
 * Returns null while nothing is stored (EnsureYearRecap computes it first). The viewer is always this request's
 * (the owner, an admin's `?as=` preview, or a visitor of the opt-in public page): third parties follow the viewer's
 * rules, never the owner's.
 */
readonly final class GetYearRecap
{
    private const int CO_PUZZLERS = 5;
    private const int PERCENTILE_FROM = 50;
    private const int PERCENTILE_UP_TO = 99;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private PersonalityCalculator $personalityCalculator,
    ) {
    }

    public function forOwner(string $ownerId, int $year, bool $publicPage = false): null|YearRecap
    {
        if (Uuid::isValid($ownerId) === false) {
            return null;
        }

        /** @var false|array{streak_opted_out: bool, ranking_opted_out: bool, payload: string, computed_at: string, public_page_open: bool} $row */
        $row = $this->database->executeQuery(
            'SELECT owner.streak_opted_out, owner.ranking_opted_out, recap.payload, recap.computed_at,
                (recap.public_page_enabled AND (owner.is_private = false OR recap.public_page_confirmed_while_private)) AS public_page_open
            FROM player_year_recap recap
            INNER JOIN player owner ON owner.id = recap.player_id
            WHERE recap.player_id = :ownerId AND recap.year = :year',
            ['ownerId' => $ownerId, 'year' => $year],
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $payload = self::map(json_decode($row['payload'], true));
        $counts = self::map($payload['counts'] ?? null);
        $solves = self::int($counts['solves'] ?? null);
        $community = $this->community($year);
        $puzzles = $this->puzzles($this->puzzleIdsOf($payload, $community));

        $habits = self::map($payload['habits'] ?? null);
        $distributions = [];

        foreach (self::map($community['habits'] ?? null) as $habit => $stored) {
            $distributions[(string) $habit] = RankDistribution::fromArray(self::map($stored));
        }
        $personality = $habits === [] ? null : $this->personalityCalculator->pick($solves, $habits, $distributions);

        return new YearRecap(
            playerId: strtolower($ownerId),
            year: $year,
            tier: PuzzledTier::fromSolves($solves),
            computedAt: new DateTimeImmutable($row['computed_at'], new DateTimeZone('UTC')),
            solves: $solves,
            pieces: self::int($counts['pieces'] ?? null),
            seconds: self::int($counts['seconds'] ?? null),
            distinctPuzzles: self::int($counts['distinctPuzzles'] ?? null),
            brands: self::int($counts['brands'] ?? null),
            activeDays: self::int($counts['activeDays'] ?? null),
            firstTries: self::int($counts['firstTries'] ?? null),
            months: self::months($payload['months'] ?? null),
            bestMonth: self::intOrNull($payload['bestMonth'] ?? null),
            streak: $row['streak_opted_out'] ? null : self::streak(self::map($payload['streak'] ?? null)),
            covers: array_values(array_filter(array_map(
                static fn (mixed $puzzleId): null|RecapPuzzle => is_string($puzzleId) ? ($puzzles[$puzzleId] ?? null) : null,
                self::list($payload['covers'] ?? null),
            ))),
            first: self::puzzleOnDay(self::map($payload['first'] ?? null), $puzzles),
            last: self::puzzleOnDay(self::map($payload['last'] ?? null), $puzzles),
            biggest: $puzzles[self::string(self::map($payload['biggest'] ?? null)['puzzleId'] ?? null)] ?? null,
            speed: self::speed(self::map($payload['speed'] ?? null), $puzzles),
            coPuzzlers: $this->coPuzzlers(self::list($payload['coPuzzlers'] ?? null), $publicPage ? strtolower($ownerId) : null),
            events: $this->events(self::list($payload['events'] ?? null)),
            colours: self::colours(self::map($payload['colours'] ?? null), $puzzles),
            themes: self::themes(self::list($payload['themes'] ?? null)),
            personality: $personality,
            personalityReason: $personality === null ? null : self::personalityReason(self::map($payload['habitCounts'] ?? null), $personality->value),
            personalityOneIn: $personality === null ? null : self::oneIn(self::map($community['personalities'] ?? null), $personality->value),
            percentile: $row['ranking_opted_out'] || $solves === 0 ? null : self::percentile(self::map($community['solveCounts'] ?? null), $solves),
            community: self::communityOf($community, $puzzles),
            publicPageOpen: $row['public_page_open'],
        );
    }

    /**
     * The community tier with nobody's facts - a guest's story (the community's year, then "sign in to see your own").
     * Null while no snapshot is stored or it holds no totals.
     */
    public function forCommunity(int $year): null|YearRecap
    {
        $community = $this->community($year);
        $recapCommunity = self::communityOf($community, $this->puzzles($this->puzzleIdsOf([], $community)));

        if ($recapCommunity === null) {
            return null;
        }

        return new YearRecap(
            playerId: '',
            year: $year,
            tier: PuzzledTier::Community,
            computedAt: $this->clock->now(),
            solves: 0,
            pieces: 0,
            seconds: 0,
            distinctPuzzles: 0,
            brands: 0,
            activeDays: 0,
            firstTries: 0,
            months: null,
            bestMonth: null,
            streak: null,
            covers: [],
            first: null,
            last: null,
            biggest: null,
            speed: null,
            coPuzzlers: [],
            events: [],
            colours: null,
            themes: [],
            personality: null,
            personalityReason: null,
            personalityOneIn: null,
            percentile: null,
            community: $recapCommunity,
        );
    }

    /**
     * @return array<mixed>
     */
    private function community(int $year): array
    {
        $payload = $this->database->executeQuery(
            'SELECT payload FROM year_recap_community WHERE year = :year',
            ['year' => $year],
        )->fetchOne();

        return is_string($payload) ? self::map(json_decode($payload, true)) : [];
    }

    /**
     * @param array<mixed> $payload
     * @param array<mixed> $community
     * @return list<string>
     */
    private function puzzleIdsOf(array $payload, array $community): array
    {
        $ids = self::list($payload['covers'] ?? null);

        foreach (['first', 'last', 'biggest', 'speed'] as $fact) {
            $ids[] = self::map($payload[$fact] ?? null)['puzzleId'] ?? null;
        }

        foreach (self::list($community['podium'] ?? null) as $entry) {
            $ids[] = self::map($entry)['puzzleId'] ?? null;
        }

        foreach (self::list(self::map($payload['colours'] ?? null)['puzzles'] ?? null) as $entry) {
            $ids[] = self::map($entry)['puzzleId'] ?? null;
        }

        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id))));
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, RecapPuzzle>
     */
    private function puzzles(array $puzzleIds): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        /** @var list<array{id: string, name: string, image: null|string, pieces_count: int, brand_name: null|string, picture_hidden: bool}> $rows */
        $rows = $this->database->executeQuery(
            'SELECT p.id, p.name, p.image, p.pieces_count, m.name AS brand_name,
                (p.hide_image_until IS NOT NULL AND p.hide_image_until > :now) AS picture_hidden
            FROM puzzle p
            LEFT JOIN manufacturer m ON m.id = p.manufacturer_id
            WHERE p.id IN (:puzzleIds)
                AND (p.hide_until IS NULL OR p.hide_until <= :now)',
            ['puzzleIds' => $puzzleIds, 'now' => $this->now()],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $puzzles = [];

        foreach ($rows as $row) {
            $puzzles[$row['id']] = new RecapPuzzle(
                puzzleId: $row['id'],
                name: $row['name'],
                brandName: $row['brand_name'],
                image: $row['picture_hidden'] ? null : $row['image'],
                piecesCount: $row['pieces_count'],
                pictureHidden: $row['picture_hidden'],
            );
        }

        return $puzzles;
    }

    /**
     * @param list<mixed> $stored
     * @param null|string $blockedByOwner the owner on their public page: the players they blocked are left out too
     * @return list<RecapCoPuzzler>
     */
    private function coPuzzlers(array $stored, null|string $blockedByOwner): array
    {
        /** @var array<string, int> $counts */
        $counts = [];

        foreach ($stored as $entry) {
            $entry = self::map($entry);
            $playerId = $entry['playerId'] ?? null;

            if (is_string($playerId) && Uuid::isValid($playerId)) {
                $counts[strtolower($playerId)] = self::int($entry['solves'] ?? null);
            }
        }

        if ($counts === []) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('pl');
        $notHidden = $this->hiddenPlayers->sqlExclude('pl.id');
        $parameters = ['playerIds' => array_keys($counts)];
        $notBlockedByOwner = '';

        if ($blockedByOwner !== null) {
            $notBlockedByOwner = ' AND NOT EXISTS (SELECT 1 FROM user_block WHERE user_block.blocker_id = :ownerId AND user_block.blocked_id = pl.id)';
            $parameters['ownerId'] = $blockedByOwner;
        }

        /** @var list<array{id: string, name: null|string, code: string, avatar: null|string, is_private: bool}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT pl.id, pl.name, pl.code, pl.avatar, {$isPrivate} AS is_private
            FROM player pl
            WHERE pl.id IN (:playerIds){$notHidden}{$notBlockedByOwner}",
            $parameters,
            ['playerIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $players = [];

        foreach ($rows as $row) {
            $players[strtolower($row['id'])] = $row;
        }

        $coPuzzlers = [];

        // The stored order: most shared solves first
        foreach ($counts as $playerId => $solves) {
            $player = $players[$playerId] ?? null;

            if ($player === null) {
                continue;
            }

            $coPuzzlers[] = $player['is_private']
                ? RecapCoPuzzler::masked($solves)
                : new RecapCoPuzzler($player['id'], $player['code'], $player['name'], $player['avatar'], $solves, false);

            if (count($coPuzzlers) === self::CO_PUZZLERS) {
                break;
            }
        }

        return $coPuzzlers;
    }

    /**
     * @param list<mixed> $stored
     * @return list<RecapEvent>
     */
    private function events(array $stored): array
    {
        /** @var array<string, array{date: DateTimeImmutable, precision: DatePrecision, solves: int}> $attended */
        $attended = [];

        foreach ($stored as $entry) {
            $entry = self::map($entry);
            $competitionId = $entry['competitionId'] ?? null;
            $date = self::date($entry['date'] ?? null);

            if (is_string($competitionId) && Uuid::isValid($competitionId) && $date !== null) {
                $attended[strtolower($competitionId)] = [
                    'date' => $date,
                    'precision' => self::precision($entry['precision'] ?? null),
                    'solves' => self::int($entry['solves'] ?? null),
                ];
            }
        }

        if ($attended === []) {
            return [];
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        /** @var list<array{id: string, name: string, slug: null|string, series_slug: null|string, location_country_code: null|string}> $rows */
        $rows = $this->database->executeQuery(
            "SELECT c.id, c.name, c.slug, cs.slug AS series_slug, c.location_country_code
            FROM competition c
            LEFT JOIN competition_series cs ON cs.id = c.series_id
            WHERE c.id IN (:competitionIds)
                AND {$visible}",
            ['competitionIds' => array_keys($attended)],
            ['competitionIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $competitions = [];

        foreach ($rows as $row) {
            $competitions[strtolower($row['id'])] = $row;
        }

        $events = [];

        foreach ($attended as $competitionId => $attendance) {
            $competition = $competitions[$competitionId] ?? null;

            if ($competition !== null) {
                $events[] = new RecapEvent(
                    competitionId: $competition['id'],
                    name: $competition['name'],
                    slug: $competition['slug'],
                    seriesSlug: $competition['series_slug'],
                    countryCode: $competition['location_country_code'],
                    date: $attendance['date'],
                    datePrecision: $attendance['precision'],
                    solves: $attendance['solves'],
                );
            }
        }

        return $events;
    }

    /**
     * @param array<mixed> $community
     * @param array<string, RecapPuzzle> $puzzles
     */
    private static function communityOf(array $community, array $puzzles): null|RecapCommunity
    {
        $totals = self::map($community['totals'] ?? null);

        if ($totals === []) {
            return null;
        }

        $podium = [];

        foreach (self::list($community['podium'] ?? null) as $entry) {
            $entry = self::map($entry);
            $puzzle = $puzzles[self::string($entry['puzzleId'] ?? null)] ?? null;

            if ($puzzle !== null) {
                $podium[] = new RecapPodiumPuzzle($puzzle, self::int($entry['players'] ?? null));
            }
        }

        return new RecapCommunity(
            puzzlers: self::int($totals['puzzlers'] ?? null),
            solves: self::int($totals['solves'] ?? null),
            pieces: self::int($totals['pieces'] ?? null),
            podium: $podium,
        );
    }

    /**
     * @param array<mixed> $habitCounts
     */
    private static function personalityReason(array $habitCounts, string $personality): null|RecapPersonalityReason
    {
        $stored = self::map($habitCounts[$personality] ?? null);
        $count = self::int($stored['count'] ?? null);
        $of = self::int($stored['of'] ?? null);

        // "0 of your 40 puzzles" is no reason (every habit ranked the same, the tie order picked one the player lacks)
        return $count > 0 && $of > 0 ? new RecapPersonalityReason($count, $of) : null;
    }

    /**
     * Counted over today's personalities only: a snapshot computed before one was dropped (the Polisher, 2026-12-09)
     * may still carry its count while the new snapshot is computed - it is no "1 in N" of anybody now
     *
     * @param array<mixed> $personalities
     */
    private static function oneIn(array $personalities, string $personality): null|int
    {
        $current = array_intersect_key($personalities, array_flip(YearRecapPersonResults::habitColumns()));
        $sharing = self::int($current[$personality] ?? null);
        $everybody = array_sum(array_map(self::int(...), $current));

        if ($sharing === 0 || $everybody === 0) {
            return null;
        }

        return max(1, (int) round($everybody / $sharing));
    }

    /**
     * @param array<mixed> $solveCounts
     */
    private static function percentile(array $solveCounts, int $solves): null|int
    {
        if ($solveCounts === []) {
            return null;
        }

        $distribution = RankDistribution::fromArray($solveCounts);

        if ($distribution->people === 0) {
            return null;
        }

        // Never "more than 100 %": a recap newer than the snapshot can be past everybody stored - capped at 99
        $percentile = min(self::PERCENTILE_UP_TO, (int) floor(100 * $distribution->countBelow((float) $solves) / $distribution->people));

        return $percentile >= self::PERCENTILE_FROM ? $percentile : null;
    }

    /**
     * @param array<mixed> $stored
     */
    private static function streak(array $stored): null|RecapStreak
    {
        $from = self::date($stored['from'] ?? null);
        $to = self::date($stored['to'] ?? null);
        $days = self::int($stored['days'] ?? null);

        return $from !== null && $to !== null && $days > 1 ? new RecapStreak($days, $from, $to) : null;
    }

    /**
     * @param array<mixed> $stored
     * @param array<string, RecapPuzzle> $puzzles
     */
    private static function puzzleOnDay(array $stored, array $puzzles): null|RecapPuzzleOnDay
    {
        $puzzle = $puzzles[self::string($stored['puzzleId'] ?? null)] ?? null;
        $date = self::date($stored['date'] ?? null);

        return $puzzle !== null && $date !== null ? new RecapPuzzleOnDay($puzzle, $date) : null;
    }

    /**
     * @param array<mixed> $stored
     * @param array<string, RecapPuzzle> $puzzles
     */
    private static function speed(array $stored, array $puzzles): null|RecapSpeed
    {
        $puzzle = $puzzles[self::string($stored['puzzleId'] ?? null)] ?? null;
        $date = self::date($stored['date'] ?? null);
        $seconds = self::int($stored['seconds'] ?? null);

        if ($puzzle === null || $date === null || $seconds <= 0) {
            return null;
        }

        return new RecapSpeed(
            puzzle: $puzzle,
            pieces: self::int($stored['pieces'] ?? null),
            seconds: $seconds,
            date: $date,
            datePrecision: self::precision($stored['precision'] ?? null),
            previousBestSeconds: self::intOrNull($stored['previousBest'] ?? null),
            isNewBest: ($stored['isNewBest'] ?? false) === true,
        );
    }

    /**
     * The colour slide's facts: the mosaic's tiles - a secret or gone puzzle and a secret picture are left out
     * entirely (not even its colour), a puzzle without a picture is a tile of its analysed colour or left out - and
     * the chips of known families. Null without a chip (not one puzzle of the year analysed): the slide is not shown.
     *
     * @param array<mixed> $stored
     * @param array<string, RecapPuzzle> $puzzles
     */
    private static function colours(array $stored, array $puzzles): null|RecapColours
    {
        $tiles = [];

        foreach (self::list($stored['puzzles'] ?? null) as $entry) {
            $entry = self::map($entry);
            $puzzle = $puzzles[self::string($entry['puzzleId'] ?? null)] ?? null;
            $hex = self::string($entry['hex'] ?? null);
            $hex = preg_match('/^#[0-9a-f]{6}$/', $hex) === 1 ? $hex : null;

            if ($puzzle === null || $puzzle->pictureHidden || ($puzzle->image === null && $hex === null)) {
                continue;
            }

            $tiles[] = new RecapColourTile($puzzle->puzzleId, $puzzle->image, $hex);
        }

        $families = [];

        foreach (self::map($stored['families'] ?? null) as $family => $share) {
            if (is_string($family) && (is_float($share) || is_int($share))) {
                $families[$family] = (float) $share;
            }
        }

        $chips = [];

        foreach (self::list($stored['chips'] ?? null) as $chip) {
            $chip = self::map($chip);
            $hex = self::string($chip['hex'] ?? null);
            $family = self::string($chip['family'] ?? null);

            if (preg_match('/^#[0-9a-f]{6}$/', $hex) === 1 && RecapColourChip::isKnown($family)) {
                $chips[] = new RecapColourChip($family, $hex, self::int($chip['stripes'] ?? null));
            }
        }

        // The slide says the year's colours: without one analysed puzzle (no chip) it is not shown at all
        if ($chips === []) {
            return null;
        }

        return new RecapColours($tiles, $families, $chips);
    }

    /**
     * @param list<mixed> $stored
     * @return list<RecapTheme>
     */
    private static function themes(array $stored): array
    {
        $themes = [];

        foreach ($stored as $theme) {
            $theme = self::map($theme);
            $tag = self::string($theme['tag'] ?? null);

            if ($tag !== '') {
                $themes[] = new RecapTheme($tag, self::int($theme['puzzles'] ?? null));
            }
        }

        return $themes;
    }

    /**
     * @return null|list<int>
     */
    private static function months(mixed $stored): null|array
    {
        $months = array_map(self::int(...), self::list($stored));

        return count($months) === 12 && array_sum($months) > 0 ? $months : null;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private static function intOrNull(mixed $value): null|int
    {
        return is_int($value) ? $value : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function precision(mixed $value): DatePrecision
    {
        return DatePrecision::ofStored(is_string($value) ? $value : null);
    }

    private static function date(mixed $value): null|DateTimeImmutable
    {
        if (is_string($value) === false || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
