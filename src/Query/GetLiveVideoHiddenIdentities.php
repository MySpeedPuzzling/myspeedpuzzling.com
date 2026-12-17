<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Who in an event's live video rooms a player must not see (docs/features/player-blocklist.md: `user_block`, the
 * blocker never sees the blocked) - as the identities the rooms use. For the holder of a personal link, who need not be
 * signed in: the player is the one the participant row names, not the viewer of the request (so not HiddenPlayers).
 *
 * - `p:{participant}`: the blocked player's rows in the event, and everybody who shares a pair or team with one of them
 *   in the round - the camera shows the whole table -, except the viewer's own pair or team;
 * - `h:{random}`: a blocked host (RealtimeKit) - the page keeps their voice, the round's instructions, without a name or a
 *   camera (assets/online/realtimekit_session.js). LiveKit's `m:{player}` is left out: this list goes to the page, and a
 *   block an admin imposed must not hand it the protected player's id.
 */
readonly final class GetLiveVideoHiddenIdentities
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<string>
     */
    public function forPlayer(string $competitionId, string $roundId, string $viewerId): array
    {
        $query = <<<SQL
WITH blocked AS (
    SELECT blocked_id AS player_id FROM user_block WHERE blocker_id = :viewerId
),
blocked_participant AS (
    SELECT participant.id
    FROM competition_participant participant
    INNER JOIN blocked ON blocked.player_id = participant.player_id
    WHERE participant.competition_id = :competitionId
),
own_team AS (
    SELECT entry.team_id
    FROM competition_participant_round entry
    INNER JOIN competition_participant participant ON participant.id = entry.participant_id
    WHERE entry.round_id = :roundId AND participant.player_id = :viewerId AND entry.team_id IS NOT NULL
),
blocked_team AS (
    SELECT entry.team_id
    FROM competition_participant_round entry
    INNER JOIN blocked_participant ON blocked_participant.id = entry.participant_id
    WHERE entry.round_id = :roundId AND entry.team_id IS NOT NULL
        AND entry.team_id NOT IN (SELECT team_id FROM own_team)
)
SELECT 'p:' || id FROM blocked_participant
WHERE NOT EXISTS (
    SELECT 1 FROM competition_participant_round entry
    WHERE entry.participant_id = blocked_participant.id AND entry.team_id IN (SELECT team_id FROM own_team)
)
UNION
SELECT 'p:' || entry.participant_id
FROM competition_participant_round entry
WHERE entry.round_id = :roundId AND entry.team_id IN (SELECT team_id FROM blocked_team)
UNION
SELECT 'h:' || host.public_id
FROM live_video_host host
INNER JOIN blocked ON blocked.player_id = host.player_id
WHERE host.competition_id = :competitionId
ORDER BY 1
SQL;

        /** @var list<string> $identities */
        $identities = $this->database->fetchFirstColumn($query, [
            'viewerId' => $viewerId,
            'competitionId' => $competitionId,
            'roundId' => $roundId,
        ]);

        return $identities;
    }
}
