<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EditionRoundDetail;
use SpeedPuzzling\Web\Results\RoundResult;
use SpeedPuzzling\Web\Results\RoundResultPlayer;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\EventResultsImport\UnclaimedSolo;
use SpeedPuzzling\Web\Value\RoundResultStatus;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTeamName;
use SpeedPuzzling\Web\Value\SkillTier;
use SpeedPuzzling\Web\Value\TimeGap;

/**
 * Times puzzlers added for one competition round, per round puzzle, in result order. Deliberately without
 * positions: only puzzlers who added their time are here, so "1." would read as an official placing it is not.
 *
 * - The solving times linked to the round (puzzle_solving_time.competition_round_id, kept current by
 *   SolvingTimeRoundResolver + RoundResultsReconciler).
 * - One result per player (solo) or per group of puzzlers (duo/team): their EARLIEST time. There is no date
 *   check on the round link, so a later practice run on the same puzzle is linked too - and it is faster.
 * - Finished within the limit (by time), then unfinished (by pieces placed), then over the limit without
 *   pieces reported (by time).
 * - Where the organizer's results were imported, all of them come first: a result somebody added who is not in them has
 *   no place and stands after them (RoundResult::$addedBesideOrganizer), so the winner stays the first row.
 * - Private players are left out exactly like on the puzzle page: a solo result unless it is the viewer's
 *   own, a group only when every member is private and the viewer is not one of them.
 * - Players the viewer blocked are left out too: their solo result, and any group they took part in unless
 *   the viewer took part as well (docs/features/player-blocklist.md).
 */
readonly final class GetRoundResults
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
    ) {
    }

    /**
     * @return array<string, list<RoundResult>> keyed by puzzle id
     */
    public function forRound(EditionRoundDetail $round, null|string $viewerPlayerId): array
    {
        return $this->read($round, $viewerPlayerId)[0];
    }

    /**
     * forRound() and the relay teams of the round (relaysForRound()) from the same one statement - what the round page
     * shows, without a statement more for a round without relays.
     *
     * @return array{array<string, list<RoundResult>>, list<RoundResult>}
     */
    public function forRoundWithRelays(EditionRoundDetail $round, null|string $viewerPlayerId): array
    {
        return $this->read($round, $viewerPlayerId);
    }

    /**
     * The relay teams of a relay round (docs/features/event-results-import/solo-and-relays.md §2): one row per team,
     * ranked by the relay's total of the round's puzzles - its results of each puzzle have no time of their own, so
     * forRound() never lists them. The team is read from its first result (the lowest id - claims go through it), the
     * same people as its other one. Hidden like forRound()'s groups: blocked players, every member private. Empty for
     * every other round.
     *
     * @return list<RoundResult>
     */
    public function relaysForRound(EditionRoundDetail $round, null|string $viewerPlayerId): array
    {
        return $this->read($round, $viewerPlayerId)[1];
    }

    /**
     * @return array{array<string, list<RoundResult>>, list<RoundResult>} the results per puzzle, the relay teams
     */
    private function read(EditionRoundDetail $round, null|string $viewerPlayerId): array
    {
        // An imported single person nobody has claimed: named by the sheet (solo-and-relays.md §1)
        $unclaimedSoloName = UnclaimedSolo::sqlName('pst');
        // A team's name at the event - the organizer's, never replaced by a claim (event-results-import README "Display")
        $eventTeamName = EventTeamName::sql('pst');

        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    pst.id AS time_id,
    pst.puzzle_id,
    pst.team,
    -- A relay team's result has no time of its own: the relay's total (solo-and-relays.md §2)
    COALESCE(pst.seconds_to_solve, relay.seconds) AS seconds_to_solve,
    pst.relay_result_id,
    pst.pieces_placed,
    pst.finished_later_seconds,
    pst.time_limit_seconds,
    pst.kept_going_seconds,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    p.pieces_count,
    -- From the organizer's results sheet (docs/features/event-results-import/) - the event's official results
    pst.created_via = 'event_import' AS from_organizer,
    COALESCE(
        {$eventTeamName},
        {$unclaimedSoloName}
    ) AS team_name,
    owner.id AS owner_id,
    owner.name AS owner_name,
    owner.code AS owner_code,
    owner.country AS owner_country,
    {$this->privateProfileAccess->sqlIsPrivate('owner')} AS owner_is_private,
    owner.ranking_opted_out AS owner_ranking_opted_out,
    ps.skill_tier AS owner_skill_tier
FROM puzzle_solving_time pst
INNER JOIN puzzle p ON p.id = pst.puzzle_id
LEFT JOIN relay_result relay ON relay.id = pst.relay_result_id
-- No tracker on an imported event result nobody has claimed yet (docs/features/event-results-import/README.md)
LEFT JOIN player owner ON owner.id = pst.player_id
LEFT JOIN player_skill ps ON ps.player_id = owner.id AND ps.pieces_count = p.pieces_count
WHERE pst.competition_round_id = :roundId
    AND pst.suspicious = false
    AND (pst.seconds_to_solve IS NOT NULL OR pst.pieces_placed IS NOT NULL OR pst.relay_result_id IS NOT NULL)
ORDER BY COALESCE(pst.finished_at, pst.tracked_at), pst.tracked_at, pst.id
SQL,
            ['roundId' => $round->id],
        )->fetchAllAssociative();

        /** @var list<array{time_id: string, puzzle_id: string, team: null|string, seconds_to_solve: null|int|string, relay_result_id: null|string, pieces_placed: null|int|string, finished_later_seconds: null|int|string, time_limit_seconds: null|int|string, kept_going_seconds: null|int|string, finished_at: null|string, finished_at_precision: null|string, tracked_at: string, pieces_count: int|string, from_organizer: null|bool, team_name: null|string, owner_id: null|string, owner_name: null|string, owner_code: null|string, owner_country: null|string, owner_is_private: null|bool, owner_ranking_opted_out: null|bool, owner_skill_tier: null|int|string}> $rows */

        $members = $this->loadGroupMembers($rows);
        // Without a limit every finished time is within it
        $limitSeconds = $round->minutesLimit === null ? PHP_INT_MAX : $round->minutesLimit * 60;

        /** @var array<string, array<string, true>> $seenPerPuzzle */
        $seenPerPuzzle = [];
        /** @var array<string, list<array{players: non-empty-list<RoundResultPlayer>, row: array{time_id: string, puzzle_id: string, seconds_to_solve: null|int|string, pieces_placed: null|int|string, finished_later_seconds: null|int|string, time_limit_seconds: null|int|string, kept_going_seconds: null|int|string, finished_at: null|string, finished_at_precision: null|string, from_organizer: null|bool, team_name: null|string, ...}, status: RoundResultStatus}>> $candidates */
        $candidates = [];
        /** @var array<string, array{players: non-empty-list<RoundResultPlayer>, row: array{time_id: string, puzzle_id: string, seconds_to_solve: null|int|string, pieces_placed: null|int|string, finished_later_seconds: null|int|string, time_limit_seconds: null|int|string, kept_going_seconds: null|int|string, finished_at: null|string, finished_at_precision: null|string, from_organizer: null|bool, team_name: null|string, ...}, status: RoundResultStatus}> $relayCandidates by relay */
        $relayCandidates = [];
        $relaysSeen = [];

        foreach ($rows as $row) {
            $piecesCount = (int) $row['pieces_count'];

            // A relay team: one row, read from its first result (the lowest id - a team's results share their day, so
            // the id decides the order)
            if ($row['relay_result_id'] !== null) {
                if (isset($relaysSeen[$row['relay_result_id']])) {
                    continue;
                }
                $relaysSeen[$row['relay_result_id']] = true;

                $players = $this->players($row, $members, $piecesCount);

                if ($this->isHiddenFrom($players, $viewerPlayerId) === false) {
                    $relayCandidates[$row['relay_result_id']] = [
                        'players' => $players,
                        'row' => $row,
                        'status' => (int) $row['seconds_to_solve'] <= $limitSeconds ? RoundResultStatus::Finished : RoundResultStatus::OverLimit,
                    ];
                }

                continue;
            }

            $players = $this->players($row, $members, $piecesCount);
            $identification = $this->identification($row, $players);

            // Rows come earliest first, so the first one per player/group is their result
            if (isset($seenPerPuzzle[$row['puzzle_id']][$identification])) {
                continue;
            }
            $seenPerPuzzle[$row['puzzle_id']][$identification] = true;

            if ($this->isHiddenFrom($players, $viewerPlayerId)) {
                continue;
            }

            $seconds = $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null;

            $status = match (true) {
                $row['pieces_placed'] !== null => RoundResultStatus::Unfinished,
                $seconds !== null && $seconds <= $limitSeconds => RoundResultStatus::Finished,
                default => RoundResultStatus::OverLimit,
            };

            $candidates[$row['puzzle_id']][] = ['players' => $players, 'row' => $row, 'status' => $status];
        }

        $results = [];

        foreach ($candidates as $puzzleId => $puzzleCandidates) {
            $results[$puzzleId] = $this->order($puzzleCandidates);
        }

        // Ranked by the total; ties in the order the teams were imported (order() sorts stably)
        ksort($relayCandidates);

        return [$results, $this->order(array_values($relayCandidates))];
    }

    /**
     * @param list<array{players: non-empty-list<RoundResultPlayer>, row: array{time_id: string, puzzle_id: string, seconds_to_solve: null|int|string, pieces_placed: null|int|string, finished_later_seconds: null|int|string, time_limit_seconds: null|int|string, kept_going_seconds: null|int|string, finished_at: null|string, finished_at_precision: null|string, from_organizer: null|bool, team_name: null|string, ...}, status: RoundResultStatus}> $candidates
     * @return list<RoundResult>
     */
    private function order(array $candidates): array
    {
        $statusOrder = [
            RoundResultStatus::Finished->value => 0,
            RoundResultStatus::Unfinished->value => 1,
            RoundResultStatus::OverLimit->value => 2,
        ];

        $hasOrganizerResults = array_any($candidates, static fn (array $candidate): bool => $candidate['row']['from_organizer'] === true);
        $isAddedBesideOrganizer = static fn (array $candidate): bool => $hasOrganizerResults && $candidate['row']['from_organizer'] !== true;

        // usort is stable, so equal results keep the earliest-first order
        usort($candidates, static function (array $a, array $b) use ($statusOrder, $isAddedBesideOrganizer): int {
            $byOrganizer = $isAddedBesideOrganizer($a) <=> $isAddedBesideOrganizer($b);

            if ($byOrganizer !== 0) {
                return $byOrganizer;
            }

            $byStatus = $statusOrder[$a['status']->value] <=> $statusOrder[$b['status']->value];

            if ($byStatus !== 0) {
                return $byStatus;
            }

            if ($a['status'] === RoundResultStatus::Unfinished) {
                return (int) $b['row']['pieces_placed'] <=> (int) $a['row']['pieces_placed'];
            }

            return (int) $a['row']['seconds_to_solve'] <=> (int) $b['row']['seconds_to_solve'];
        });

        $ordered = [];
        // The organizer's results are ranked among themselves (equal times share a place) - a time somebody logged
        // themselves never moves an official place
        $rankedSeconds = array_map(
            static fn (array $candidate): null|int => $candidate['row']['from_organizer'] === true && $candidate['status'] === RoundResultStatus::Finished
                ? (int) $candidate['row']['seconds_to_solve']
                : null,
            $candidates,
        );
        $gaps = TimeGap::listOf($rankedSeconds);
        $rank = 0;
        $ranked = 0;
        $previousSeconds = null;

        foreach ($candidates as $index => $candidate) {
            $row = $candidate['row'];
            $seconds = $rankedSeconds[$index];

            if ($seconds !== null) {
                $ranked++;

                if ($seconds !== $previousSeconds) {
                    $rank = $ranked;
                }

                $previousSeconds = $seconds;
            }

            $ordered[] = new RoundResult(
                timeId: $row['time_id'],
                puzzleId: $row['puzzle_id'],
                players: $candidate['players'],
                status: $candidate['status'],
                seconds: $row['seconds_to_solve'] !== null ? (int) $row['seconds_to_solve'] : null,
                piecesPlaced: $row['pieces_placed'] !== null ? (int) $row['pieces_placed'] : null,
                finishedLaterSeconds: $row['finished_later_seconds'] !== null ? (int) $row['finished_later_seconds'] : null,
                timeLimitSeconds: $row['time_limit_seconds'] !== null ? (int) $row['time_limit_seconds'] : null,
                keptGoingSeconds: $row['kept_going_seconds'] !== null ? (int) $row['kept_going_seconds'] : null,
                finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
                teamName: $row['team_name'],
                fromOrganizer: $row['from_organizer'] === true,
                rank: $seconds !== null ? $rank : null,
                gap: $seconds !== null ? $gaps[$index] : null,
                datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
                relayResultId: isset($row['relay_result_id']) && is_string($row['relay_result_id']) ? $row['relay_result_id'] : null,
                addedBesideOrganizer: $isAddedBesideOrganizer($candidate),
            );
        }

        return $ordered;
    }

    /**
     * @param list<array{team: null|string, ...}> $rows
     * @return array<string, array{name: null|string, code: string, country: null|string, is_private: bool, ranking_opted_out: bool, skill_tiers: array<int, int>}>
     */
    private function loadGroupMembers(array $rows): array
    {
        $memberIds = [];

        foreach ($rows as $row) {
            foreach ($this->decodeTeam($row['team']) as $puzzler) {
                if ($puzzler['player_id'] !== null) {
                    $memberIds[$puzzler['player_id']] = true;
                }
            }
        }

        if ($memberIds === []) {
            return [];
        }

        $memberRows = $this->database->executeQuery(
            <<<SQL
SELECT player.id, player.name, player.code, player.country, {$this->privateProfileAccess->sqlIsPrivate('player')} AS is_private, player.ranking_opted_out, ps.pieces_count, ps.skill_tier
FROM player
LEFT JOIN player_skill ps ON ps.player_id = player.id
WHERE player.id IN (:ids)
SQL,
            ['ids' => array_keys($memberIds)],
            ['ids' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $members = [];

        foreach ($memberRows as $memberRow) {
            /** @var array{id: string, name: null|string, code: string, country: null|string, is_private: bool, ranking_opted_out: bool, pieces_count: null|int|string, skill_tier: null|int|string} $memberRow */
            $members[$memberRow['id']] ??= [
                'name' => $memberRow['name'],
                'code' => $memberRow['code'],
                'country' => $memberRow['country'],
                'is_private' => $memberRow['is_private'],
                'ranking_opted_out' => $memberRow['ranking_opted_out'],
                'skill_tiers' => [],
            ];

            if ($memberRow['pieces_count'] !== null && $memberRow['skill_tier'] !== null) {
                $members[$memberRow['id']]['skill_tiers'][(int) $memberRow['pieces_count']] = (int) $memberRow['skill_tier'];
            }
        }

        return $members;
    }

    /**
     * @param array{time_id: string, team: null|string, owner_id: null|string, owner_name: null|string, owner_code: null|string, owner_country: null|string, owner_is_private: null|bool, owner_ranking_opted_out: null|bool, owner_skill_tier: null|int|string, ...} $row
     * @param array<string, array{name: null|string, code: string, country: null|string, is_private: bool, ranking_opted_out: bool, skill_tiers: array<int, int>}> $members
     * @return non-empty-list<RoundResultPlayer>
     */
    private function players(array $row, array $members, int $piecesCount): array
    {
        $team = $this->decodeTeam($row['team']);

        if ($team === [] && $row['owner_id'] === null) {
            // An imported single person nobody has claimed (solo-and-relays.md §1): one anonymous spot, shown by its name
            return [new RoundResultPlayer(
                playerId: null,
                playerName: null,
                playerCode: null,
                playerCountry: null,
                isPrivate: false,
                skillTierName: null,
                rankingOptedOut: false,
                anonymousSlot: UnclaimedSolo::slotOf($row['time_id']),
            )];
        }

        if ($team === []) {
            assert($row['owner_code'] !== null);

            return [new RoundResultPlayer(
                playerId: $row['owner_id'],
                playerName: $row['owner_name'],
                playerCode: strtoupper($row['owner_code']),
                playerCountry: CountryCode::fromCode($row['owner_country']),
                isPrivate: $row['owner_is_private'] === true,
                skillTierName: $this->skillTierName($row['owner_skill_tier']),
                rankingOptedOut: $row['owner_ranking_opted_out'] === true,
            )];
        }

        $players = [];

        foreach ($team as $puzzler) {
            $member = $puzzler['player_id'] !== null ? ($members[$puzzler['player_id']] ?? null) : null;

            if ($member === null) {
                $players[] = new RoundResultPlayer(
                    playerId: null,
                    playerName: $puzzler['player_name'],
                    playerCode: null,
                    playerCountry: null,
                    isPrivate: false,
                    skillTierName: null,
                    rankingOptedOut: false,
                    anonymousSlot: $puzzler['anonymous_slot'] ?? null,
                );

                continue;
            }

            $players[] = new RoundResultPlayer(
                playerId: $puzzler['player_id'],
                playerName: $member['name'] ?? $puzzler['player_name'],
                playerCode: strtoupper($member['code']),
                playerCountry: CountryCode::fromCode($member['country']),
                isPrivate: $member['is_private'],
                skillTierName: $this->skillTierName($member['skill_tiers'][$piecesCount] ?? null),
                rankingOptedOut: $member['ranking_opted_out'],
            );
        }

        return $players;
    }

    /**
     * Same identity the puzzle page groups by: the player, or the sorted set of puzzlers of a group.
     *
     * An anonymous slot of an imported event result is unique to its team - nameless, every anonymous team would read
     * the same (docs/features/event-results-import/README.md).
     *
     * @param array{team: null|string, owner_id: null|string, ...} $row
     * @param non-empty-list<RoundResultPlayer> $players
     */
    private function identification(array $row, array $players): string
    {
        if ($row['team'] === null) {
            // An imported single person nobody has claimed is their own result (the slot carries the time id)
            return $row['owner_id'] ?? $players[0]->anonymousSlot ?? '';
        }

        $identifiers = array_map(
            static fn (RoundResultPlayer $player): string => $player->anonymousSlot ?? $player->playerId ?? $player->playerCode ?? $player->playerName ?? '',
            $players,
        );
        sort($identifiers);

        return implode('.', $identifiers);
    }

    /**
     * @param non-empty-list<RoundResultPlayer> $players
     */
    private function isHiddenFrom(array $players, null|string $viewerPlayerId): bool
    {
        if ($this->hasBlockedPlayer($players, $viewerPlayerId)) {
            return true;
        }

        foreach ($players as $player) {
            if ($player->isPrivate === false || ($viewerPlayerId !== null && $player->playerId === $viewerPlayerId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param non-empty-list<RoundResultPlayer> $players
     */
    private function hasBlockedPlayer(array $players, null|string $viewerPlayerId): bool
    {
        $hasBlockedPlayer = false;

        foreach ($players as $player) {
            if ($viewerPlayerId !== null && $player->playerId === $viewerPlayerId) {
                return false;
            }

            if ($this->hiddenPlayers->isHidden($player->playerId)) {
                $hasBlockedPlayer = true;
            }
        }

        return $hasBlockedPlayer;
    }

    private function skillTierName(null|int|string $tier): null|string
    {
        if ($tier === null) {
            return null;
        }

        return strtolower(SkillTier::from((int) $tier)->name);
    }

    /**
     * @return list<array{player_id: null|string, player_name: null|string, anonymous_slot?: string}>
     */
    private function decodeTeam(null|string $team): array
    {
        if ($team === null) {
            return [];
        }

        /** @var null|array{puzzlers?: list<array{player_id: null|string, player_name: null|string, anonymous_slot?: string}>} $decoded */
        $decoded = json_decode($team, true);

        return $decoded['puzzlers'] ?? [];
    }
}
