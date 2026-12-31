<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * The personal link of the signed-in player in the online event of a round - only one they opened themselves while signed in, the rule
 * of "Your event is live" (GetLiveEventCandidates): one given to somebody by mistake never opens for another account
 */
readonly final class GetOwnCompeteToken
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofRound(string $roundId, string $playerId): null|string
    {
        $going = CompetitionParticipantGoing::sql('linked');
        $isOnline = EventIsOnline::sql('c', 'cs');

        $token = $this->database->fetchOne(
            <<<SQL
SELECT linked.online_token
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_participant linked ON linked.competition_id = c.id
WHERE cr.id = :roundId
    AND linked.player_id = :playerId
    AND {$going}
    AND linked.online_token IS NOT NULL
    AND linked.connected_at IS NOT NULL
    AND linked.online_link_confirmed_at >= linked.connected_at
    AND {$isOnline}
    AND EXISTS (
        SELECT 1 FROM online_round
        INNER JOIN competition_round timed_round ON timed_round.id = online_round.round_id
        WHERE timed_round.competition_id = c.id
    )
ORDER BY linked.id
LIMIT 1
SQL,
            ['roundId' => $roundId, 'playerId' => $playerId],
        );

        return is_string($token) ? $token : null;
    }
}
