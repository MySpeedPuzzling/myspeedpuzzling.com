<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzleCardTimes;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\Puzzler;

/**
 * The viewer's own times on the one puzzle whose card they open (docs/features/puzzle-card.md): the counts and the best times
 * of every list (GetPlayerPuzzleTimes), then - only for somebody who has solved it - what those do not know: a time that waits
 * for verification, whether the puzzle's picture is still secret, and who the best time together was with. Their own
 * history stays whole whoever they blocked; a private partner is masked as in their results.
 */
readonly final class GetPuzzleCardTimes
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private GetPlayerPuzzleTimes $getPlayerPuzzleTimes,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    public function ofPlayer(string $playerId, string $puzzleId): PuzzleCardTimes
    {
        $times = $this->getPlayerPuzzleTimes->forPuzzles($playerId, [$puzzleId])[$puzzleId] ?? null;

        if ($times === null) {
            return new PuzzleCardTimes();
        }

        $kindOfTime = PuzzleCardLines::sqlKindOfTime('pst');
        $pictureIsSecret = PuzzleCardLines::sqlPictureIsSecret('mine.puzzle_id');
        [$solo, $soloWaiting, $group, $groupWaiting] = [PuzzleCardLines::SOLO, PuzzleCardLines::SOLO_WAITING, PuzzleCardLines::GROUP, PuzzleCardLines::GROUP_WAITING];

        $query = <<<SQL
WITH mine AS (
    SELECT pst.id, pst.puzzle_id, pst.puzzling_type, pst.team, pst.seconds_to_solve, {$kindOfTime} AS kind
    FROM puzzle_solving_time pst
    WHERE pst.puzzle_id = :puzzleId
        AND pst.seconds_to_solve IS NOT NULL
        AND (
            pst.player_id = :playerId
            OR (pst.team IS NOT NULL AND (pst.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID))))
        )
),
best_together AS (
    -- The pair's best, a team's only without one - as the card leads with
    SELECT mine.team
    FROM mine
    WHERE mine.kind = '{$group}'
    ORDER BY (mine.puzzling_type = 'duo') DESC, mine.seconds_to_solve, mine.id
    LIMIT 1
)
SELECT
    COALESCE(bool_or(mine.kind = '{$solo}'), false) AS has_solo,
    COALESCE(bool_or({$pictureIsSecret}), false) AS picture_is_secret,
    COALESCE(bool_or(mine.kind = '{$group}'), false) AS has_group,
    min(mine.seconds_to_solve) FILTER (WHERE mine.kind = '{$soloWaiting}') AS waiting_solo_seconds,
    min(mine.seconds_to_solve) FILTER (WHERE mine.kind = '{$groupWaiting}') AS waiting_group_seconds,
    (
        SELECT JSON_AGG(
            JSON_BUILD_OBJECT(
                'player_id', member.puzzler ->> 'player_id',
                'player_name', COALESCE(p.name, member.puzzler ->> 'player_name'),
                'player_code', p.code,
                'player_country', p.country,
                'is_private', {$this->privateProfileAccess->sqlIsPrivate('p')},
                'anonymous_slot', member.puzzler ->> 'anonymous_slot'
            ) ORDER BY member.position
        )
        FROM best_together
        CROSS JOIN LATERAL json_array_elements(best_together.team -> 'puzzlers') WITH ORDINALITY AS member(puzzler, position)
        LEFT JOIN player p ON p.id = (member.puzzler ->> 'player_id')::uuid
    ) AS partners
FROM mine
SQL;

        /** @var array{has_solo: bool, picture_is_secret: bool, has_group: bool, waiting_solo_seconds: null|int, waiting_group_seconds: null|int, partners: null|string} $row */
        $row = $this->database->fetchAssociative($query, ['playerId' => $playerId, 'puzzleId' => $puzzleId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')]);

        $kinds = array_filter([
            $solo => $row['has_solo'],
            $soloWaiting => $row['waiting_solo_seconds'] !== null,
            $group => $row['has_group'],
            $groupWaiting => $row['waiting_group_seconds'] !== null,
        ]);

        $partners = $row['partners'] === null ? [] : array_values(Puzzler::createPuzzlersFromJson($row['partners'], $playerId));
        $known = array_values(array_filter($partners, static fn (Puzzler $partner): bool => $partner->anonymousSlot === null));

        return new PuzzleCardTimes(
            solveCount: $times->solveCountAny,
            bestSoloSeconds: $times->fastestSeconds,
            bestPairSeconds: $times->fastestPairSeconds,
            bestTeamSeconds: $times->fastestTeamSeconds,
            waitingSoloSeconds: $row['waiting_solo_seconds'],
            waitingGroupSeconds: $row['waiting_group_seconds'],
            lines: PuzzleCardLines::of($kinds, $row['picture_is_secret']),
            partners: $known,
            unclaimedPartners: count($partners) - count($known),
        );
    }
}
