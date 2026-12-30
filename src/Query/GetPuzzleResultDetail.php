<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Exceptions\PuzzleResultNotFound;
use SpeedPuzzling\Web\Results\PuzzleResultAttempt;
use SpeedPuzzling\Web\Results\PuzzleResultDetail;
use SpeedPuzzling\Web\Results\PuzzleResultStanding;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\ResultPhotoPaths;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\EventResultsImport\UnclaimedSolo;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\EventResultsImport\EventTeamName;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * One player's - or one exact pair's / team's - results on one puzzle, opened from one of its times
 * (docs/features/puzzle-result-detail.md). Two statements: the attempts (with the puzzle and the subject)
 * and the standing on the leaderboard.
 */
readonly final class GetPuzzleResultDetail
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
        private HiddenPlayers $hiddenPlayers,
        private ClockInterface $clock,
        private ResultPhotosVisibility $resultPhotosVisibility,
    ) {
    }

    /**
     * @throws PuzzleResultNotFound
     */
    public function byTimeId(string $timeId, null|string $viewerPlayerId): PuzzleResultDetail
    {
        if (Uuid::isValid($timeId) === false) {
            throw new PuzzleResultNotFound();
        }

        // Solo: hidden with its player. Group: by its members alone (the viewer's own group times stay)
        $notHidden = $this->hiddenPlayers->sqlExclude('(CASE WHEN pst.team IS NULL THEN pst.player_id END)')
            . $this->hiddenPlayers->sqlExcludeTeam('pst.team');

        $tierPieces = PlayerHeader::TIER_PIECES_COUNT;
        $unclaimedSlot = UnclaimedSolo::sqlSlot('focus_time');
        $unclaimedName = UnclaimedSolo::sqlName('focus_time');
        $eventTeamName = EventTeamName::sql('focus_time');
        // A relay team's result is no result of the puzzle (solo-and-relays.md §2): not found when opened, never listed -
        // the profile and the round page link the relay's round instead
        $focusNotRelay = IsRelayResult::notRelay('focus_time');
        $notRelay = IsRelayResult::notRelay('pst');
        // The puzzle's hide dates come from `focus` - every attempt is of its puzzle
        $photoEditable = ResultPhotosVisibility::sqlEditableBy('pst');
        $photoShown = $this->resultPhotosVisibility->sqlShownToOthers('pst', 'focus');

        // The subject is the opened time's solo player, or its exact pair/team (`puzzling_team_id`) - never the URL.
        // Everything about the opened time - puzzle, brand, player, skill tier, team name, members - is read once in
        // `focus`, as lookups by key, and not joined into the attempts: every relation in the outer join multiplied
        // the planner's work (2.3 ms planning for 0.1 ms execution, docs/features/puzzle-result-detail.md "Query shape")
        $query = <<<SQL
WITH focus AS MATERIALIZED (
    SELECT
        focus_time.id,
        focus_time.puzzle_id,
        focus_time.player_id,
        focus_time.puzzling_type,
        focus_time.puzzling_team_id,
        focus_time.team,
        COALESCE(
            {$eventTeamName},
            {$unclaimedName}
        ) AS team_name,
        puzzle.name AS puzzle_name,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
        CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
        puzzle.pieces_count,
        -- Whether its photos may be shown (ResultPhotosVisibility): a hidden puzzle shows none
        puzzle.hide_until,
        puzzle.hide_image_until,
        (SELECT manufacturer.name FROM manufacturer WHERE manufacturer.id = puzzle.manufacturer_id) AS manufacturer_name,
        focus_player.name AS player_name,
        focus_player.code AS player_code,
        focus_player.country AS player_country,
        focus_player.avatar AS player_avatar,
        -- Already masked for the viewer (PrivateProfileAccess)
        {$this->privateProfileAccess->sqlIsPrivate('focus_player')} AS is_private_for_viewer,
        (SELECT ps.skill_tier FROM player_skill ps WHERE ps.player_id = focus_player.id AND ps.pieces_count = {$tierPieces}) AS skill_tier,
        focus_player.ranking_opted_out,
        CASE WHEN focus_time.team IS NOT NULL THEN (
            SELECT JSON_AGG(
                JSON_BUILD_OBJECT(
                    'player_id', member.player ->> 'player_id',
                    'player_name', COALESCE(p.name, member.player ->> 'player_name'),
                    'player_code', p.code,
                    'player_country', p.country,
                    'player_avatar', p.avatar,
                    'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                    'skill_tier', ps_member.skill_tier,
                    'ranking_opted_out', COALESCE(p.ranking_opted_out, false),
                    'anonymous_slot', member.player ->> 'anonymous_slot'
                ) ORDER BY member.ordinality
            )
            FROM json_array_elements(focus_time.team -> 'puzzlers') WITH ORDINALITY AS member(player, ordinality)
                LEFT JOIN player p ON p.id = (member.player ->> 'player_id')::UUID
                LEFT JOIN player_skill ps_member ON ps_member.player_id = p.id AND ps_member.pieces_count = {$tierPieces}
        )
        -- An imported single person nobody has claimed (solo-and-relays.md §1): one anonymous spot, named by the sheet
        WHEN {$unclaimedSlot} IS NOT NULL THEN JSON_BUILD_ARRAY(JSON_BUILD_OBJECT(
            'player_id', NULL,
            'player_name', NULL,
            'player_code', NULL,
            'player_country', NULL,
            'is_private', false,
            'anonymous_slot', {$unclaimedSlot}
        )) END AS players
    FROM puzzle_solving_time focus_time
        INNER JOIN puzzle ON puzzle.id = focus_time.puzzle_id
        -- No tracker on an imported event result nobody has claimed yet (docs/features/event-results-import/README.md)
        LEFT JOIN player focus_player ON focus_player.id = focus_time.player_id
    WHERE focus_time.id = :timeId
        AND {$focusNotRelay}
        -- The brand was an inner join and puzzle.manufacturer_id is nullable: no brand stays "not found"
        AND puzzle.manufacturer_id IS NOT NULL
),
-- Split by kind, so each branch walks its own index instead of every time of the puzzle
subject_times AS (
    SELECT focus.id FROM focus
    UNION
    SELECT pst.id
    FROM focus
        INNER JOIN puzzle_solving_time pst ON pst.player_id = focus.player_id
            AND pst.puzzle_id = focus.puzzle_id
            AND pst.puzzling_type = focus.puzzling_type
            AND pst.team IS NULL
    WHERE focus.team IS NULL
    UNION
    SELECT pst.id
    FROM focus
        INNER JOIN puzzle_solving_time pst ON pst.puzzling_team_id = focus.puzzling_team_id
            AND pst.puzzle_id = focus.puzzle_id
            AND pst.puzzling_type = focus.puzzling_type
    WHERE focus.team IS NOT NULL
)
SELECT
    pst.id AS time_id,
    pst.player_id AS tracked_by_id,
    pst.seconds_to_solve AS time,
    pst.pieces_placed,
    pst.finished_later_seconds,
    pst.time_limit_seconds,
    pst.kept_going_seconds,
    pst.finished_at,
    pst.finished_at_precision,
    pst.tracked_at,
    pst.first_attempt,
    pst.unboxed,
    pst.suspicious,
    pst.comment,
    -- The photos (docs/features/result-photos.md §4): for whoever may change the time, and for everybody else only when
    -- its player shows them to others and nobody of it is masked for the viewer - nobody else gets their paths at all
    CASE WHEN photo_access.allowed THEN pst.finished_puzzle_photo END AS finished_puzzle_photo,
    CASE WHEN pst.finished_puzzle_photo IS NOT NULL AND photo_access.allowed THEN (
        SELECT json_agg(rp.path ORDER BY rp.position) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id
    ) END AS extra_photos,
    (pst.created_via = :eventImport) AS imported_from_event,
    -- The official result of its round was solved offline (online-competitions/venue-parts.md §7) - public once published
    EXISTS (
        SELECT 1
        FROM competition_participant_round offline_entry
        INNER JOIN competition_round offline_round ON offline_round.id = offline_entry.round_id AND offline_round.results_published_at IS NOT NULL
        INNER JOIN competition_participant offline_person ON offline_person.id = offline_entry.participant_id AND offline_person.deleted_at IS NULL
        LEFT JOIN competition_team offline_team ON offline_team.id = offline_entry.team_id
        WHERE offline_entry.round_id = pst.competition_round_id
            AND offline_person.player_id = pst.player_id
            AND COALESCE(offline_team.result_solved_offline_at, offline_entry.result_solved_offline_at) IS NOT NULL
    ) AS solved_offline,
    competition.id AS competition_id,
    competition.shortcut AS competition_shortcut,
    competition.name AS competition_name,
    competition.slug AS competition_slug,
    cs.name AS competition_series_name,
    cs.shortcut AS competition_series_shortcut,
    cs.slug AS competition_series_slug,
    focus.puzzling_type,
    focus.puzzling_team_id::varchar AS team_id,
    focus.team_name,
    focus.puzzle_id,
    focus.puzzle_name,
    focus.puzzle_image,
    focus.puzzle_image_ratio,
    focus.pieces_count,
    focus.manufacturer_name,
    focus.player_id,
    focus.player_name,
    focus.player_code,
    focus.player_country,
    focus.player_avatar,
    focus.is_private_for_viewer AS is_private,
    focus.skill_tier,
    focus.ranking_opted_out,
    focus.players,
    -- "Link my results" to an event not public yet (creation-wizard.md "Backfill"): the link waits in waiting_event_link
    -- and the time stays unlinked. Its event's name only for whoever may change the time (the tracker or a registered
    -- member - PuzzleResultAttempt::isEditableBy()), never for anybody else: the event is not public
    CASE WHEN pst.player_id = CAST(:viewerId AS UUID) OR EXISTS (
        SELECT 1
        FROM json_array_elements(pst.team -> 'puzzlers') AS viewer_member(player)
        WHERE (viewer_member.player ->> 'player_id') = CAST(:viewerId AS VARCHAR)
    ) THEN (
        SELECT COALESCE(waiting_competition.name, waiting_series.name)
        FROM waiting_event_link waiting
            LEFT JOIN competition waiting_competition ON waiting_competition.id = waiting.competition_id
            LEFT JOIN competition_series waiting_series ON waiting_series.id = waiting.series_id
        WHERE waiting.puzzle_solving_time_id = pst.id
    ) END AS waiting_event_name,
    -- "Choose the round" (shared-puzzles-and-divisions.md §2.4 row 16): linked to its event, in no round or in one the
    -- rule picked (not the player), for whoever may change it - the rounds that may hold it. Evaluated only for such a
    -- time (no statement of its own); PHP keeps them only when there are several
    CASE WHEN pst.competition_id IS NOT NULL
        AND pst.round_chosen = false
        AND pst.created_via IS DISTINCT FROM :eventImport
        AND (pst.player_id = CAST(:viewerId AS UUID) OR EXISTS (
            SELECT 1
            FROM json_array_elements(pst.team -> 'puzzlers') AS chooser(player)
            WHERE (chooser.player ->> 'player_id') = CAST(:viewerId AS VARCHAR)
        ))
    THEN (
        SELECT JSON_AGG(JSON_BUILD_OBJECT('id', candidate_round.id, 'name', candidate_round.name, 'generated', candidate_round.generated_name, 'current', candidate_round.id IS NOT DISTINCT FROM pst.competition_round_id) ORDER BY candidate_round.starts_at, candidate_round.name)
        FROM competition_round candidate_round
        WHERE candidate_round.competition_id = pst.competition_id
            AND candidate_round.category = pst.puzzling_type
            AND EXISTS (
                SELECT 1 FROM competition_round_puzzle candidate_puzzle
                WHERE candidate_puzzle.round_id = candidate_round.id AND candidate_puzzle.puzzle_id = pst.puzzle_id
            )
            -- An unfinished result: only a round whose limit keeps its time spent / total as stored
            -- (ChooseSolvingTimeRoundHandler - UnfinishedResult)
            AND (
                pst.pieces_placed IS NULL
                OR (pst.finished_later_seconds IS NULL AND candidate_round.minutes_limit * 60 = pst.seconds_spent)
                OR (pst.finished_later_seconds IS NOT NULL AND candidate_round.minutes_limit IS NOT NULL AND pst.finished_later_seconds > candidate_round.minutes_limit * 60)
            )
    ) END AS round_choices
FROM focus
    INNER JOIN subject_times ON true
    INNER JOIN puzzle_solving_time pst ON pst.id = subject_times.id
    LEFT JOIN competition ON competition.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = COALESCE(competition.series_id, pst.competition_series_id)
    -- Only a row with a photo asks who may see it
    LEFT JOIN LATERAL (
        SELECT (CASE WHEN {$photoEditable} THEN true ELSE {$photoShown} END) AS allowed
    ) photo_access ON pst.finished_puzzle_photo IS NOT NULL
WHERE {$notRelay}
    {$notHidden}
ORDER BY COALESCE(pst.finished_at, pst.tracked_at) DESC, pst.tracked_at DESC
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'timeId' => $timeId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'eventImport' => SolvingTimeSource::EventImport->value,
                'viewerId' => $viewerPlayerId !== null && Uuid::isValid($viewerPlayerId) ? $viewerPlayerId : null,
            ])
            ->fetchAllAssociative();

        /**
         * @var list<array{
         *     time_id: string,
         *     tracked_by_id: null|string,
         *     time: null|int,
         *     pieces_placed: null|int,
         *     finished_later_seconds: null|int,
         *     time_limit_seconds: null|int,
         *     kept_going_seconds: null|int,
         *     finished_at: null|string,
         *     finished_at_precision: null|string,
         *     tracked_at: string,
         *     first_attempt: bool,
         *     unboxed: bool,
         *     suspicious: bool,
         *     comment: null|string,
         *     finished_puzzle_photo: null|string,
         *     extra_photos: null|string,
         *     imported_from_event: null|bool,
         *     solved_offline: bool,
         *     competition_id: null|string,
         *     competition_shortcut: null|string,
         *     competition_name: null|string,
         *     competition_slug: null|string,
         *     competition_series_name: null|string,
         *     competition_series_shortcut: null|string,
         *     competition_series_slug: null|string,
         *     puzzling_type: string,
         *     team_id: null|string,
         *     team_name: null|string,
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_image: null|string,
         *     puzzle_image_ratio: null|string,
         *     pieces_count: int,
         *     manufacturer_name: string,
         *     player_id: null|string,
         *     player_name: null|string,
         *     player_code: null|string,
         *     player_country: null|string,
         *     player_avatar: null|string,
         *     is_private: null|bool,
         *     skill_tier: null|int,
         *     ranking_opted_out: bool,
         *     players: null|string,
         *     waiting_event_name: null|string,
         *     round_choices: null|string,
         * }> $rows
         */

        $focusRow = null;

        foreach ($rows as $row) {
            if ($row['time_id'] === $timeId) {
                $focusRow = $row;
                break;
            }
        }

        // Unknown time, or the viewer has hidden its player / a member
        if ($focusRow === null) {
            throw new PuzzleResultNotFound();
        }

        $player = Puzzler::fromDatabaseRow($focusRow);
        $players = $focusRow['players'] !== null ? array_values(Puzzler::createPuzzlersFromJson($focusRow['players'])) : null;

        $memberPlayerIds = [];
        foreach ($players ?? [] as $member) {
            if ($member->playerId !== null) {
                $memberPlayerIds[] = $member->playerId;
            }
        }

        $viewerIsSubject = $viewerPlayerId !== null && (
            $players === null ? $viewerPlayerId === $player->playerId : in_array($viewerPlayerId, $memberPlayerIds, true)
        );

        if ($viewerIsSubject === false && $this->isPrivateForViewer($player, $players) === true) {
            throw new PuzzleResultNotFound();
        }

        $attempts = [];

        foreach ($rows as $row) {
            $attempts[] = new PuzzleResultAttempt(
                timeId: $row['time_id'],
                trackedByPlayerId: $row['tracked_by_id'],
                time: $row['time'],
                finishedAt: $row['finished_at'] !== null ? new DateTimeImmutable($row['finished_at']) : null,
                datePrecision: DatePrecision::ofStored($row['finished_at_precision']),
                trackedAt: new DateTimeImmutable($row['tracked_at']),
                firstAttempt: $row['first_attempt'],
                unboxed: $row['unboxed'],
                suspicious: $row['suspicious'],
                comment: $row['comment'],
                finishedPuzzlePhoto: $row['finished_puzzle_photo'],
                extraPhotos: ResultPhotoPaths::fromJson($row['extra_photos']),
                competitionId: $row['competition_id'],
                competitionShortcut: $row['competition_shortcut'],
                competitionName: $row['competition_name'],
                competitionSlug: $row['competition_slug'],
                competitionSeriesName: $row['competition_series_name'],
                competitionSeriesShortcut: $row['competition_series_shortcut'],
                competitionSeriesSlug: $row['competition_series_slug'],
                memberPlayerIds: $memberPlayerIds,
                importedFromEvent: $row['imported_from_event'] === true,
                piecesPlaced: $row['pieces_placed'],
                finishedLaterSeconds: $row['finished_later_seconds'],
                waitingEventName: $row['waiting_event_name'],
                roundChoices: self::roundChoices($row['round_choices']),
                timeLimitSeconds: $row['time_limit_seconds'],
                keptGoingSeconds: $row['kept_going_seconds'],
                solvedOffline: $row['solved_offline'],
            );
        }

        [$attempts, $bestAttempt] = self::compareAttempts($attempts);

        $detail = new PuzzleResultDetail(
            focusTimeId: $timeId,
            puzzleId: $focusRow['puzzle_id'],
            puzzleName: $focusRow['puzzle_name'],
            puzzleImage: $focusRow['puzzle_image'],
            puzzleImageRatio: $focusRow['puzzle_image_ratio'] !== null ? (float) $focusRow['puzzle_image_ratio'] : null,
            piecesCount: $focusRow['pieces_count'],
            manufacturerName: $focusRow['manufacturer_name'],
            puzzlingType: $focusRow['puzzling_type'],
            player: $player,
            teamId: $players !== null ? $focusRow['team_id'] : null,
            teamName: $players !== null ? $focusRow['team_name'] : null,
            players: $players,
            attempts: $attempts,
            bestAttempt: $bestAttempt,
        );

        $hasLeaderboardTime = false;
        foreach ($attempts as $attempt) {
            if ($attempt->time !== null && $attempt->suspicious === false) {
                $hasLeaderboardTime = true;
                break;
            }
        }

        if ($hasLeaderboardTime === false) {
            return $detail;
        }

        // An imported single person nobody has claimed stands on the solo board as their own result (UnclaimedSolo)
        $subjectId = match (true) {
            $players === null => $player->playerId,
            $focusRow['puzzling_type'] === 'solo' => $players[0]->anonymousSlot ?? null,
            default => $focusRow['team_id'],
        };

        if ($subjectId === null) {
            return $detail;
        }

        return $detail->withStanding(
            $this->standing($focusRow['puzzle_id'], $focusRow['puzzling_type'], $subjectId, $viewerPlayerId),
        );
    }

    /**
     * Rank of the subject's best time on the unfiltered leaderboard of the puzzle + category, computed in one
     * aggregate without loading the leaderboard. Mirrors the PuzzleTimes component: best non-suspicious timed
     * result per subject, hidden players left out, private subjects left out like
     * PuzzlesSorter::filterOutPrivateProfiles() (solo: private and not the viewer; pair/team: only when no member
     * is visible to the viewer - a guest counts as visible - and the viewer is not a member).
     *
     * @param string $subjectId the player id (solo) or the puzzling_team id (pair / team)
     */
    public function standing(string $puzzleId, string $puzzlingType, string $subjectId, null|string $viewerPlayerId): null|PuzzleResultStanding
    {
        if ($puzzlingType === 'solo') {
            $notHidden = $this->hiddenPlayers->sqlExclude('player.id');
            $unclaimedSlot = UnclaimedSolo::sqlSlot('pst');

            $query = <<<SQL
WITH best AS (
    SELECT pst.player_id::text AS subject_id, MIN(pst.seconds_to_solve) AS best_time
    FROM puzzle_solving_time pst
        INNER JOIN player ON player.id = pst.player_id
    WHERE pst.puzzle_id = :puzzleId
        AND pst.puzzling_type = 'solo'
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
        AND ({$this->privateProfileAccess->sqlIsPrivate('player')} = false OR player.id = :viewerId)
        {$notHidden}
    GROUP BY pst.player_id
    UNION ALL
    -- An imported single person nobody has claimed is their own row on the solo tab (UnclaimedSolo, solo-and-relays.md
    -- §1) - a branch of its own, so the players' branch above keeps its plan
    SELECT {$unclaimedSlot}, pst.seconds_to_solve
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id = :puzzleId
        AND pst.puzzling_type = 'solo'
        AND pst.player_id IS NULL
        AND pst.created_via = 'event_import'
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
),
subject AS (
    SELECT best_time FROM best WHERE subject_id = :subjectId
),
-- The one above: the closest strictly faster time
above AS (
    SELECT MAX(best.best_time) AS best_time FROM best WHERE best.best_time < (SELECT best_time FROM subject)
)
SELECT
    (SELECT best_time FROM subject) AS subject_time,
    COUNT(*) AS total,
    MIN(best.best_time) AS leader_time,
    COUNT(*) FILTER (WHERE best.best_time < (SELECT best_time FROM subject)) AS faster_count,
    (SELECT best_time FROM above) AS closest_faster_time,
    COUNT(*) FILTER (WHERE best.best_time < (SELECT best_time FROM above)) AS faster_than_above_count,
    -- Same median as the leaderboard: the middle best time, the two middle ones averaged and truncated
    FLOOR(PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY best.best_time))::int AS median_time
FROM best
SQL;
        } else {
            $notHidden = $this->hiddenPlayers->sqlExcludeTeam('pst.team');

            $query = <<<SQL
WITH best AS (
    SELECT pst.puzzling_team_id AS subject_id, MIN(pst.seconds_to_solve) AS best_time
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id = :puzzleId
        AND pst.puzzling_type = :puzzlingType
        AND pst.seconds_to_solve IS NOT NULL
        AND pst.suspicious = false
        AND pst.puzzling_team_id IS NOT NULL
        {$notHidden}
    GROUP BY pst.puzzling_team_id
),
visible AS (
    SELECT best.subject_id, best.best_time
    FROM best
    WHERE EXISTS (
        SELECT 1
        FROM puzzling_team_member member
            LEFT JOIN player mp ON mp.id = member.player_id
        WHERE member.team_id = best.subject_id
            AND (
                mp.id IS NULL
                OR {$this->privateProfileAccess->sqlIsPrivate('mp')} = false
                OR mp.id = :viewerId
            )
    )
),
subject AS (
    SELECT best_time FROM visible WHERE subject_id = :subjectId
),
-- The one above: the closest strictly faster time
above AS (
    SELECT MAX(visible.best_time) AS best_time FROM visible WHERE visible.best_time < (SELECT best_time FROM subject)
)
SELECT
    (SELECT best_time FROM subject) AS subject_time,
    COUNT(*) AS total,
    MIN(visible.best_time) AS leader_time,
    COUNT(*) FILTER (WHERE visible.best_time < (SELECT best_time FROM subject)) AS faster_count,
    (SELECT best_time FROM above) AS closest_faster_time,
    COUNT(*) FILTER (WHERE visible.best_time < (SELECT best_time FROM above)) AS faster_than_above_count,
    -- Same median as the leaderboard: the middle best time, the two middle ones averaged and truncated
    FLOOR(PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY visible.best_time))::int AS median_time
FROM visible
SQL;
        }

        /**
         * @var false|array{
         *     subject_time: null|int,
         *     total: int,
         *     leader_time: null|int,
         *     faster_count: int,
         *     closest_faster_time: null|int,
         *     faster_than_above_count: int,
         *     median_time: null|int,
         * } $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'puzzlingType' => $puzzlingType,
                'subjectId' => $subjectId,
                'viewerId' => $viewerPlayerId,
            ])
            ->fetchAssociative();

        if ($row === false || $row['subject_time'] === null || $row['leader_time'] === null) {
            return null;
        }

        return new PuzzleResultStanding(
            rank: 1 + (int) $row['faster_count'],
            total: (int) $row['total'],
            subjectTime: (int) $row['subject_time'],
            leaderTime: (int) $row['leader_time'],
            closestFasterTime: $row['closest_faster_time'] !== null ? (int) $row['closest_faster_time'] : null,
            medianTime: (int) $row['median_time'],
            closestFasterRank: $row['closest_faster_time'] !== null ? 1 + (int) $row['faster_than_above_count'] : null,
        );
    }

    /**
     * @param null|list<Puzzler> $players
     */
    private function isPrivateForViewer(Puzzler $player, null|array $players): bool
    {
        if ($players === null) {
            return $player->isPrivate;
        }

        // A pair/team is private only when every member is private to the viewer - a guest is never private,
        // like on the leaderboard (PuzzlesSorter::filterOutPrivateProfiles)
        foreach ($players as $member) {
            if ($member->playerId === null || $member->isPrivate === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Marks the best attempt and computes each timed attempt's change against the timed attempt before it, and how far
     * behind the best it is. A time that waits for verification is compared with nothing, and nothing is compared with it. Attempts come newest first.
     *
     * @param non-empty-list<PuzzleResultAttempt> $attempts
     * @return array{list<PuzzleResultAttempt>, null|PuzzleResultAttempt}
     */
    private static function compareAttempts(array $attempts): array
    {
        $best = null;

        // A suspicious time (listed, with its badge) never beats a clean one
        foreach ([false, true] as $includeSuspicious) {
            foreach ($attempts as $attempt) {
                if ($attempt->time === null || ($attempt->suspicious === true && $includeSuspicious === false)) {
                    continue;
                }

                if ($best === null || $attempt->time < $best->time) {
                    $best = $attempt;
                }
            }

            if ($best !== null) {
                break;
            }
        }

        $compared = [];
        $count = count($attempts);

        for ($index = 0; $index < $count; $index++) {
            $attempt = $attempts[$index];

            if ($attempt->time === null) {
                $compared[] = $attempt;
                continue;
            }

            $isBest = $best !== null && $attempt->timeId === $best->timeId;

            if ($attempt->suspicious === true) {
                $compared[] = $attempt->withComparison(isBest: $isBest, deltaToPrevious: null);
                continue;
            }

            $previousTime = null;
            for ($older = $index + 1; $older < $count; $older++) {
                if ($attempts[$older]->time !== null && $attempts[$older]->suspicious === false) {
                    $previousTime = $attempts[$older]->time;
                    break;
                }
            }

            $deltaToPrevious = $previousTime !== null ? $attempt->time - $previousTime : null;
            $behindBest = $best !== null ? $attempt->time - $best->time : 0;

            $compared[] = $attempt->withComparison(
                isBest: $isBest,
                deltaToPrevious: $deltaToPrevious,
                behindBest: $behindBest > 0 && $behindBest !== $deltaToPrevious ? $behindBest : null,
            );
        }

        $bestCompared = null;
        foreach ($compared as $attempt) {
            if ($attempt->isBest === true) {
                $bestCompared = $attempt;
            }
        }

        return [$compared, $bestCompared];
    }

    /**
     * The rounds the viewer may place the time in - only when there are several (with one, the rule places it itself);
     * `current` = the round the rule linked it to (a player may correct it)
     *
     * @return list<array{id: string, name: string, generatedName: null|GeneratedRoundName, current: bool}>
     */
    private static function roundChoices(null|string $json): array
    {
        if ($json === null) {
            return [];
        }

        $rounds = json_decode($json, true);
        $choices = [];

        foreach (is_array($rounds) ? $rounds : [] as $round) {
            if (is_array($round) && is_string($round['id'] ?? null) && is_string($round['name'] ?? null)) {
                $choices[] = ['id' => $round['id'], 'name' => $round['name'], 'generatedName' => GeneratedRoundName::fromStored($round['generated'] ?? null), 'current' => ($round['current'] ?? false) === true];
            }
        }

        return count($choices) >= 2 ? $choices : [];
    }
}
