<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\OfficialRoundEntrants;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Results\PublishedRoundEntrant;
use SpeedPuzzling\Web\Results\PublishedRoundEntry;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ParticipantNames\PublicNames;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * The one place that turns official round entries into what the public may see (competition toolkit A5,
 * A-round-formats.md §3.4, R-review-and-plan.md §2.3) - the public round page (GetPublishedRoundResults), the
 * competitor pages and the standings read entries only through it, so they never disagree:
 *
 * - **Published rounds only** (`results_published_at` set, checked in the statement itself) and only entries with a
 *   ranked result - did not start and no result yet are the organiser's. People removed from the event
 *   (soft-deleted participants) are left out, like in the organiser's tools.
 * - Ranked over every such entry with OfficialResultsRanking, THEN the rows of players hidden from the viewer
 *   (HiddenPlayers) are dropped without renumbering (docs/features/player-blocklist.md): a solo row of a hidden
 *   player; a pair/team with a hidden linked member unless the viewer is a linked member too - main's group rule.
 * - Names are the organiser's participant names. A linked player carries their profile (`playerId`, avatar, country)
 *   only when the viewer may see them; a private player the viewer may not see (PrivateProfileAccess) keeps the
 *   organiser's name, nothing of the profile.
 * - A round that uses divisions (shared-puzzles-and-divisions.md D5): each entry carries its division and its rank
 *   within it (OfficialResultsRanking::rankWithin()) - computed with the overall rank, before the hidden rows are dropped,
 *   never renumbered (A13). The round's divisions ride on the entries statement as one JSON column (RoundDivisionsJson)
 *   - no statement more, and a round without divisions reads what it always did.
 * - A `pick` round's per-puzzle record (`result_puzzles`) comes along as stored - ids of round puzzles only; what of
 *   them a page may name is RoundPuzzlesVisibleNow's business (PublishedEntryPuzzle::listOf()).
 *
 * Drafts are the caller's: every page reading it answers 404 for an event that is not public first.
 *
 * At most two statements for any number of rounds - one for the solo rounds, one for the pair/team rounds (bringing
 * their members along as JSON); a single round runs one.
 *
 * @phpstan-type Row array{round_id: string, ref: RoundEntryRef, division_id: null|string, round_divisions: null|string, result: RoundEntryResult, missing_pieces: null|int, line_up: null|RoundEntryLineUp, puzzles: null|RoundEntryPuzzles, solved_offline: bool, qualified: bool, team_name: null|string, entrants: list<PublishedRoundEntrant>, participant_ids: list<string>, round_puzzles_count: int, viewer_has_entry: bool, viewer_name: null|string, viewer_country: null|string}
 */
readonly final class OfficialEntrantsView
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    public function forRound(string $roundId, RoundCategory $category, null|string $viewerPlayerId): OfficialRoundEntrants
    {
        return $this->forRounds([$roundId => $category], $viewerPlayerId)[$roundId];
    }

    /**
     * @param array<string, RoundCategory> $rounds round id => its category (which table holds its entries)
     * @param bool $keepHidden the public standings (competition toolkit A7) only: the rows hidden from the viewer stay,
     *     marked `hiddenFromViewer` - a standing sums every entrant first and drops the hidden rows after its own ranking
     * @param bool $asGuest what a guest sees, whoever is signed in (competition toolkit v2 S1, the cached and shared
     *     guest snapshot of a standing - PublicStandingSnapshots): no viewer, nobody hidden (the blocklist is ignored),
     *     nobody unmasked by an allow list (the raw `is_private` setting)
     * @return array<string, OfficialRoundEntrants> every requested round id - one that is not published or has nothing
     *     ranked comes empty (isEmpty())
     */
    public function forRounds(array $rounds, null|string $viewerPlayerId, bool $keepHidden = false, bool $asGuest = false): array
    {
        $viewerPlayerId = $viewerPlayerId !== null && $asGuest === false ? strtolower($viewerPlayerId) : null;
        $soloIds = [];
        $teamIds = [];

        foreach ($rounds as $roundId => $category) {
            if ($category === RoundCategory::Solo) {
                $soloIds[] = (string) $roundId;
            } else {
                $teamIds[] = (string) $roundId;
            }
        }

        /** @var array<string, list<Row>> $rowsByRound */
        $rowsByRound = [];

        // A guest's view reads the raw setting: the allow list of whoever is signed in must never reach a shared answer
        $isPrivate = $asGuest ? 'player.is_private' : $this->privateProfileAccess->sqlIsPrivate('player');

        foreach ([...$this->people($soloIds, $viewerPlayerId, $isPrivate), ...$this->teams($teamIds, $viewerPlayerId, $isPrivate)] as $row) {
            $rowsByRound[$row['round_id']][] = $row;
        }

        $result = [];

        foreach (array_keys($rounds) as $roundId) {
            $roundId = (string) $roundId;
            $result[$roundId] = $this->round($roundId, $rowsByRound[strtolower($roundId)] ?? [], $viewerPlayerId, $keepHidden, $asGuest);
        }

        return $result;
    }

    /**
     * The signed-in player's own entries of these rounds - the ones the organiser linked to them, nobody else's row is read
     * at all (a player's own list over a whole event, OwnOfficialTimes: reading every entry of 60 rounds for a handful of
     * rows took ten times as long). Published, with a result, people shown by the same rule as everywhere. A place needs
     * every entry, so these have none (PublishedRoundEntry::NO_RANK), nor one in their division.
     *
     * @param array<string, RoundCategory> $rounds round id => its category
     * @return array<string, OfficialRoundEntrants> the rounds with an entry of theirs only
     */
    public function ofViewer(array $rounds, string $viewerPlayerId): array
    {
        $viewerPlayerId = strtolower($viewerPlayerId);
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $soloIds = array_map(strval(...), array_keys(array_filter($rounds, static fn (RoundCategory $category): bool => $category === RoundCategory::Solo)));
        $teamIds = array_map(strval(...), array_keys(array_filter($rounds, static fn (RoundCategory $category): bool => $category !== RoundCategory::Solo)));
        $result = [];

        foreach ([...$this->people($soloIds, $viewerPlayerId, $isPrivate, onlyViewers: true), ...$this->teams($teamIds, $viewerPlayerId, $isPrivate, onlyViewers: true)] as $row) {
            $entries = $result[$row['round_id']]->entries ?? [];
            $entries[] = self::entry($row, PublishedRoundEntry::NO_RANK, $viewerPlayerId);

            $result[$row['round_id']] = new OfficialRoundEntrants(
                roundId: $row['round_id'],
                entries: $entries,
                rankedCount: count($entries),
                roundPuzzlesCount: $row['round_puzzles_count'],
                viewerHasEntry: true,
                viewerName: $row['viewer_name'],
                viewerCountry: $row['viewer_country'],
            );
        }

        return $result;
    }

    /**
     * @param Row $row
     */
    private static function entry(array $row, int $rank, null|string $viewerPlayerId, bool $hidden = false, null|RoundDivision $division = null, null|int $divisionRank = null): PublishedRoundEntry
    {
        return new PublishedRoundEntry(
            ref: $row['ref'],
            rank: $rank,
            result: $row['result'],
            qualified: $row['qualified'],
            isTeam: $row['ref']->isTeam(),
            teamName: $row['team_name'],
            entrants: $row['entrants'],
            isViewers: self::isViewers($row['entrants'], $viewerPlayerId),
            puzzles: $row['puzzles'],
            participantIds: $row['participant_ids'],
            hiddenFromViewer: $hidden,
            missingPieces: $row['missing_pieces'],
            division: $division,
            divisionRank: $divisionRank,
            lineUp: $row['line_up'],
            solvedOffline: $row['solved_offline'],
        );
    }

    /**
     * @param list<Row> $rows
     */
    private function round(string $roundId, array $rows, null|string $viewerPlayerId, bool $keepHidden, bool $asGuest): OfficialRoundEntrants
    {
        $results = array_map(
            static fn (array $row): RoundEntryResult => $row['result'],
            $rows,
        );
        $ranks = OfficialResultsRanking::rank($results);

        // The divisions the round uses (D5) - none: every entry is exactly what it was
        $divisions = [];
        foreach (RoundDivision::listFromJson($rows[0]['round_divisions'] ?? null) as $division) {
            $divisions[$division->id] = $division;
        }

        $divisionOf = array_map(
            static fn (array $row): null|RoundDivision => $row['division_id'] !== null ? $divisions[$row['division_id']] ?? null : null,
            $rows,
        );
        // Within each division by the overall rules, over every entry - before the hidden rows are dropped (A13)
        $divisionRanks = $divisions !== []
            ? OfficialResultsRanking::rankWithin($results, array_map(static fn (null|RoundDivision $division): null|string => $division?->id, $divisionOf))
            : [];

        $entries = [];
        $rankedCount = 0;
        $rankedCountByDivision = [];

        foreach ($rows as $index => $row) {
            $rank = $ranks[$index];

            if ($rank !== null) {
                $rankedCount++;

                $division = $divisionOf[$index];

                if ($division !== null && ($divisionRanks[$index] ?? null) !== null) {
                    $rankedCountByDivision[$division->id] = ($rankedCountByDivision[$division->id] ?? 0) + 1;
                }
            }

            if ($rank === null) {
                continue;
            }

            // Hidden AFTER ranking - the places of everybody else stay the official ones
            $hidden = $asGuest === false && $this->isHiddenFromViewer($row['entrants'], $viewerPlayerId);

            if ($hidden && $keepHidden === false) {
                continue;
            }

            $entries[] = self::entry($row, $rank, $viewerPlayerId, $hidden, $divisionOf[$index], $divisionRanks[$index] ?? null);
        }

        usort($entries, static fn (PublishedRoundEntry $a, PublishedRoundEntry $b): int => $a->rank <=> $b->rank
            ?: strcasecmp(self::sortName($a), self::sortName($b))
            ?: strcmp($a->ref->id, $b->ref->id));

        return new OfficialRoundEntrants(
            roundId: $roundId,
            entries: $entries,
            rankedCount: $rankedCount,
            roundPuzzlesCount: $rows[0]['round_puzzles_count'] ?? 0,
            viewerHasEntry: $rows[0]['viewer_has_entry'] ?? false,
            viewerName: $rows[0]['viewer_name'] ?? null,
            viewerCountry: $rows[0]['viewer_country'] ?? null,
            divisions: array_values($divisions),
            rankedCountByDivision: $rankedCountByDivision,
        );
    }

    /**
     * @param list<string> $roundIds
     * @return list<Row>
     */
    private function people(array $roundIds, null|string $viewerPlayerId, string $isPrivate, bool $onlyViewers = false): array
    {
        if ($roundIds === []) {
            return [];
        }

        $roundDivisions = RoundDivisionsJson::sql('official_round.id');
        $namesShown = GetPublicParticipantNames::sqlColumn('entrant_event');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');
        $ofViewer = $onlyViewers ? 'AND cp.player_id = CAST(:viewerId AS UUID)' : '';
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    cpr.round_id,
    cpr.id,
    cpr.result_seconds,
    cpr.result_pieces_placed,
    cpr.result_missing_pieces,
    cpr.result_in_extra_time,
    cpr.result_solved_offline_at IS NOT NULL AS solved_offline,
    cpr.result_puzzles,
    cpr.qualified_at IS NOT NULL AS qualified,
    cpr.division_id,
    {$roundDivisions} AS round_divisions,
    cp.id AS participant_id,
    cp.name AS participant_name,
    {$nameHidden} AS name_hidden,
    cp.country AS participant_country,
    official_round.competition_id,
    {$namesShown} AS names_shown,
    player.id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    player.country AS player_country,
    player.avatar AS player_avatar,
    {$isPrivate} AS player_is_private,
    (SELECT COUNT(*) FROM competition_round_puzzle crp WHERE crp.round_id = cpr.round_id) AS round_puzzles_count,
    {$this->sqlViewer('cpr', false)}
FROM competition_participant_round cpr
INNER JOIN competition_round official_round ON official_round.id = cpr.round_id AND official_round.results_published_at IS NOT NULL
INNER JOIN competition entrant_event ON entrant_event.id = official_round.competition_id
INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND cp.deleted_at IS NULL
LEFT JOIN player ON player.id = cp.player_id
WHERE cpr.round_id IN (:roundIds)
    AND (cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL)
    {$ofViewer}
SQL,
            ['roundIds' => $roundIds, 'viewerId' => $viewerPlayerId],
            ['roundIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $entries = [];

        foreach ($rows as $row) {
            /** @var array{round_id: string, id: string, result_seconds: null|int, result_pieces_placed: null|int, result_missing_pieces: null|int, result_in_extra_time: bool, solved_offline: bool, result_puzzles: null|string, qualified: bool, division_id: null|string, round_divisions: null|string, participant_id: string, participant_name: string, name_hidden: bool, participant_country: null|string, competition_id: string, names_shown: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_country: null|string, player_avatar: null|string, player_is_private: null|bool, round_puzzles_count: int|string, viewer_has_entry: bool, viewer_name: null|string, viewer_country: null|string} $row */
            $names = $this->getPublicParticipantNames->forEvent($row['competition_id'], $row['names_shown']);
            $entries[] = [
                'round_id' => strtolower($row['round_id']),
                'ref' => RoundEntryRef::participantRound($row['id']),
                'division_id' => $row['division_id'] !== null ? strtolower($row['division_id']) : null,
                'round_divisions' => $row['round_divisions'],
                'result' => RoundEntryResult::fromColumns($row['result_seconds'], $row['result_pieces_placed'], false, $row['result_in_extra_time']),
                'missing_pieces' => $row['result_seconds'] !== null ? $row['result_missing_pieces'] : null,
                'line_up' => null,
                'puzzles' => RoundEntryPuzzles::fromStored($row['result_puzzles']),
                'solved_offline' => $row['solved_offline'],
                'qualified' => $row['qualified'],
                'team_name' => null,
                'participant_ids' => [strtolower($row['participant_id'])],
                'entrants' => [self::entrant($row['participant_name'], $row['participant_country'], $row['player_id'], $row['player_code'], $row['player_country'], $row['player_avatar'], $row['player_is_private'] === true, $viewerPlayerId, $names, $row['player_name'], $row['name_hidden'])],
                'round_puzzles_count' => (int) $row['round_puzzles_count'],
                'viewer_has_entry' => $row['viewer_has_entry'],
                'viewer_name' => $row['viewer_name'],
                'viewer_country' => $row['viewer_country'],
            ];
        }

        return $entries;
    }

    /**
     * @param list<string> $roundIds
     * @return list<Row>
     */
    private function teams(array $roundIds, null|string $viewerPlayerId, string $isPrivate, bool $onlyViewers = false): array
    {
        if ($roundIds === []) {
            return [];
        }

        $roundDivisions = RoundDivisionsJson::sql('official_round.id');
        $namesShown = GetPublicParticipantNames::sqlColumn('entrant_event');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');
        $nameOrder = GetPublicParticipantNames::sqlOrder('cp');
        $ofViewer = $onlyViewers
            ? 'AND EXISTS (SELECT 1 FROM competition_participant_round own_entry INNER JOIN competition_participant own_participant ON own_participant.id = own_entry.participant_id AND own_participant.deleted_at IS NULL WHERE own_entry.team_id = ct.id AND own_participant.player_id = CAST(:viewerId AS UUID))'
            : '';
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    ct.round_id,
    ct.id,
    ct.name,
    official_round.competition_id,
    {$namesShown} AS names_shown,
    ct.result_seconds,
    ct.result_pieces_placed,
    ct.result_missing_pieces,
    ct.result_in_extra_time,
    ct.result_solved_offline_at IS NOT NULL AS solved_offline,
    ct.result_line_up,
    ct.result_puzzles,
    ct.qualified_at IS NOT NULL AS qualified,
    ct.division_id,
    {$roundDivisions} AS round_divisions,
    (SELECT COUNT(*) FROM competition_round_puzzle crp WHERE crp.round_id = ct.round_id) AS round_puzzles_count,
    {$this->sqlViewer('ct', true)},
    (
        SELECT json_agg(json_build_object(
            'participant_id', cp.id,
            'name', cp.name,
            'name_hidden', {$nameHidden},
            'country', cp.country,
            'player_id', player.id,
            'player_name', player.name,
            'player_code', player.code,
            'player_country', player.country,
            'player_avatar', player.avatar,
            'player_is_private', {$isPrivate}
        ) ORDER BY {$nameOrder}, cp.id)
        FROM competition_participant_round cpr
        INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND cp.deleted_at IS NULL
        LEFT JOIN player ON player.id = cp.player_id
        WHERE cpr.team_id = ct.id
    ) AS members
FROM competition_team ct
INNER JOIN competition_round official_round ON official_round.id = ct.round_id AND official_round.results_published_at IS NOT NULL
INNER JOIN competition entrant_event ON entrant_event.id = official_round.competition_id
WHERE ct.round_id IN (:roundIds)
    AND (ct.result_seconds IS NOT NULL OR ct.result_pieces_placed IS NOT NULL)
    {$ofViewer}
SQL,
            ['roundIds' => $roundIds, 'viewerId' => $viewerPlayerId],
            ['roundIds' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $entries = [];

        foreach ($rows as $row) {
            /** @var array{round_id: string, id: string, name: null|string, competition_id: string, names_shown: null|string, result_seconds: null|int, result_pieces_placed: null|int, result_missing_pieces: null|int, result_in_extra_time: bool, solved_offline: bool, result_line_up: null|string, result_puzzles: null|string, qualified: bool, division_id: null|string, round_divisions: null|string, round_puzzles_count: int|string, members: null|string, viewer_has_entry: bool, viewer_name: null|string, viewer_country: null|string} $row */
            /** @var list<array{participant_id: string, name: string, name_hidden: bool, country: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_country: null|string, player_avatar: null|string, player_is_private: null|bool}> $members */
            $members = $row['members'] !== null ? json_decode($row['members'], true, flags: JSON_THROW_ON_ERROR) : [];
            $names = $this->getPublicParticipantNames->forEvent($row['competition_id'], $row['names_shown']);

            $entries[] = [
                'round_id' => strtolower($row['round_id']),
                'ref' => RoundEntryRef::team($row['id']),
                'division_id' => $row['division_id'] !== null ? strtolower($row['division_id']) : null,
                'round_divisions' => $row['round_divisions'],
                'result' => RoundEntryResult::fromColumns($row['result_seconds'], $row['result_pieces_placed'], false, $row['result_in_extra_time']),
                'missing_pieces' => $row['result_seconds'] !== null ? $row['result_missing_pieces'] : null,
                'line_up' => $row['result_line_up'] !== null ? RoundEntryLineUp::tryFrom($row['result_line_up']) : null,
                'puzzles' => RoundEntryPuzzles::fromStored($row['result_puzzles']),
                'solved_offline' => $row['solved_offline'],
                'qualified' => $row['qualified'],
                'team_name' => $names->teamName($row['name'], $members),
                'participant_ids' => array_map(static fn (array $member): string => strtolower($member['participant_id']), $members),
                'entrants' => array_map(
                    static fn (array $member): PublishedRoundEntrant => self::entrant($member['name'], $member['country'], $member['player_id'], $member['player_code'], $member['player_country'], $member['player_avatar'], $member['player_is_private'] === true, $viewerPlayerId, $names, $member['player_name'], $member['name_hidden']),
                    $members,
                ),
                'round_puzzles_count' => (int) $row['round_puzzles_count'],
                'viewer_has_entry' => $row['viewer_has_entry'],
                'viewer_name' => $row['viewer_name'],
                'viewer_country' => $row['viewer_country'],
            ];
        }

        return $entries;
    }

    /**
     * Columns about the viewer (the same on every row of a round): linked to any entry of the row's round - did not
     * start and no result yet included, in a pair/team round only as a member of a pair/team - and their name and
     * country.
     */
    private function sqlViewer(string $entryAlias, bool $teams): string
    {
        $inTeam = $teams ? 'AND viewer_entry.team_id IS NOT NULL' : '';

        return <<<SQL
    EXISTS (
        SELECT 1
        FROM competition_participant_round viewer_entry
        INNER JOIN competition_participant viewer_participant ON viewer_participant.id = viewer_entry.participant_id AND viewer_participant.deleted_at IS NULL
        WHERE viewer_entry.round_id = {$entryAlias}.round_id
            AND viewer_participant.player_id = CAST(:viewerId AS UUID)
            {$inTeam}
    ) AS viewer_has_entry,
    (SELECT viewer.name FROM player viewer WHERE viewer.id = CAST(:viewerId AS UUID)) AS viewer_name,
    (SELECT viewer.country FROM player viewer WHERE viewer.id = CAST(:viewerId AS UUID)) AS viewer_country
SQL;
    }

    /**
     * One person of an entry as a public page may show them - the masking rule above, shared with the competitor
     * pages (GetCompetitorPage), which show the entrant of rounds without a ranked result too. The name is the event's
     * public name ($names: shortened when the event chose so - participant-names-privacy.md); a shortened name of a
     * player the viewer may see carries their MySpeedPuzzling name too ($playerName, `profileName`).
     *
     * A name the organisers hid ($isNameHidden, hidden-names.md) is hidden from everybody, a friend and the person too:
     * no country, no profile, and no recorded name anything could be matched by.
     */
    public static function entrant(
        string $name,
        null|string $country,
        null|string $playerId,
        null|string $playerCode,
        null|string $playerCountry,
        null|string $playerAvatar,
        bool $playerIsPrivate,
        null|string $viewerPlayerId,
        PublicNames $names,
        null|string $playerName,
        bool $isNameHidden,
    ): PublishedRoundEntrant {
        $playerId = $playerId !== null ? strtolower($playerId) : null;

        if ($isNameHidden) {
            return new PublishedRoundEntrant(
                playerName: $names->hiddenName,
                playerCountry: null,
                playerId: null,
                playerAvatar: null,
                // Never rendered - whose entry it is: the person's own "You", and the blocklist
                linkedPlayerId: $playerId,
                linkedPlayerCode: null,
                recordedName: '',
                isNameHidden: true,
            );
        }

        // A private player stays the organiser's name only - unless it is the viewer, or they let the viewer see them
        $visible = $playerId !== null && ($playerIsPrivate === false || $playerId === $viewerPlayerId);

        return new PublishedRoundEntrant(
            playerName: $names->name($name, false),
            playerCountry: CountryCode::fromCode($country ?? ($visible ? $playerCountry : null)),
            playerId: $visible ? $playerId : null,
            playerAvatar: $visible ? $playerAvatar : null,
            linkedPlayerId: $playerId,
            linkedPlayerCode: $playerCode !== null ? strtoupper($playerCode) : null,
            recordedName: $name,
            profileName: $visible && $names->isShortened() && $playerCode !== null ? PlayerDisplayName::of($playerName, $playerCode) : null,
        );
    }

    /**
     * The blocklist's group rule for one entry (the person, or the members of a pair/team): hidden from the viewer when
     * a linked player is hidden from them - unless the viewer is one of them. Shared with the competitor pages.
     *
     * @param list<PublishedRoundEntrant> $entrants
     */
    public function isHiddenFromViewer(array $entrants, null|string $viewerPlayerId): bool
    {
        if (self::isViewers($entrants, $viewerPlayerId)) {
            return false;
        }

        foreach ($entrants as $entrant) {
            if ($this->hiddenPlayers->isHidden($entrant->linkedPlayerId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<PublishedRoundEntrant> $entrants
     */
    public static function isViewers(array $entrants, null|string $viewerPlayerId): bool
    {
        if ($viewerPlayerId === null) {
            return false;
        }

        foreach ($entrants as $entrant) {
            if ($entrant->linkedPlayerId === $viewerPlayerId) {
                return true;
            }
        }

        return false;
    }

    private static function sortName(PublishedRoundEntry $entry): string
    {
        return $entry->teamName ?? implode(', ', array_map(
            static fn (PublishedRoundEntrant $entrant): string => $entrant->playerName,
            $entry->entrants,
        ));
    }
}
