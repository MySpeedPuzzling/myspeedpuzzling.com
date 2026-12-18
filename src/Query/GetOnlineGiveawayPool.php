<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OnlineGiveawayPoolPerson;

/**
 * The people a giveaway of the event may draw from, before its own choices (docs/features/online-competitions/
 * venue-parts.md §6 "Steps" 2, "Rules") - one statement, for nobody in particular (the draw is the same whoever looks;
 * blocks are a viewer's and only hide a name on the read side):
 *
 * - the event's list: going (CompetitionParticipantGoing - not removed, not waiting on a waitlist);
 * - **never its hosts**: a row linked to one of the event's organisers (GetCompetitionOrganisers' legs - its creator and
 *   maintainers, its series' and its organisation's);
 * - **nobody kept out of the event's video** (an active LiveVideoBan of the row or its player - a host removed them from
 *   the venue);
 * - **each person once**: a player with several rows of the event counts by the lowest row id.
 *
 * Each person comes with `came` (checked in at the venue, or a phone of theirs took part in an online round of the event
 * - an `online_entry` of their entry or, in a pair/team, of their team's) and `finished` (an official finished time in a
 * round of the event - their own entry's or their pair's/team's) and `unofficial` (an accepted unofficial result naming
 * their row - part H; a sender not on the list has no row and is never drawn). OnlineGiveawayPoolRule applies the giveaway's pool,
 * its excluded names and its earlier winners. Sorted by participant id: the order the draw stores.
 */
readonly final class GetOnlineGiveawayPool
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<OnlineGiveawayPoolPerson>
     */
    public function ofCompetition(string $competitionId, DateTimeImmutable $now): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $query = <<<SQL
WITH organisers AS (
    SELECT c.added_by_player_id AS player_id FROM competition c WHERE c.id = :competitionId
    UNION
    SELECT cm.player_id FROM competition_maintainer cm WHERE cm.competition_id = :competitionId
    UNION
    SELECT cs.added_by_player_id FROM competition c INNER JOIN competition_series cs ON cs.id = c.series_id WHERE c.id = :competitionId
    UNION
    SELECT csm.player_id FROM competition c INNER JOIN competition_series_maintainer csm ON csm.competition_series_id = c.series_id WHERE c.id = :competitionId
    UNION
    SELECT o.added_by_player_id FROM competition c
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    INNER JOIN organization o ON o.id = COALESCE(c.organization_id, cs.organization_id)
    WHERE c.id = :competitionId
    UNION
    SELECT om.player_id FROM competition c
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    INNER JOIN organization_maintainer om ON om.organization_id = COALESCE(c.organization_id, cs.organization_id)
    WHERE c.id = :competitionId
)
SELECT DISTINCT ON (COALESCE(cp.player_id::text, cp.id::text))
    cp.id::text AS participant_id,
    cp.player_id::text AS player_id,
    cp.name,
    (
        cp.checked_in_at IS NOT NULL
        OR EXISTS (
            SELECT 1
            FROM competition_participant_round cpr
            INNER JOIN competition_round r ON r.id = cpr.round_id AND r.competition_id = cp.competition_id
            WHERE cpr.participant_id = cp.id
              AND (
                  EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id)
                  OR (cpr.team_id IS NOT NULL AND EXISTS (
                      SELECT 1 FROM competition_participant_round mate INNER JOIN online_entry mate_entry ON mate_entry.entry_id = mate.id
                      WHERE mate.team_id = cpr.team_id
                  ))
              )
        )
    ) AS came,
    EXISTS (
        SELECT 1
        FROM competition_participant_round cpr
        INNER JOIN competition_round r ON r.id = cpr.round_id AND r.competition_id = cp.competition_id
        LEFT JOIN competition_team t ON t.id = cpr.team_id
        WHERE cpr.participant_id = cp.id
          AND (cpr.result_seconds IS NOT NULL OR t.result_seconds IS NOT NULL)
    ) AS finished,
    EXISTS (
        SELECT 1 FROM round_unofficial_result u
        WHERE u.participant_id = cp.id AND u.competition_id = cp.competition_id AND u.status = 'accepted'
    ) AS unofficial
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
  AND {$going}
  AND (cp.player_id IS NULL OR cp.player_id NOT IN (SELECT player_id FROM organisers WHERE player_id IS NOT NULL))
  AND NOT EXISTS (
      SELECT 1 FROM live_video_ban ban
      WHERE ban.competition_id = cp.competition_id
        AND (ban.participant_id = cp.id OR (cp.player_id IS NOT NULL AND ban.player_id = cp.player_id))
        AND (ban.until IS NULL OR ban.until > :now)
  )
ORDER BY COALESCE(cp.player_id::text, cp.id::text), cp.id
SQL;

        /** @var list<array{participant_id: string, player_id: null|string, name: null|string, came: bool, finished: bool, unofficial: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, [
            'competitionId' => strtolower($competitionId),
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        $people = array_map(static fn (array $row): OnlineGiveawayPoolPerson => new OnlineGiveawayPoolPerson(
            participantId: strtolower($row['participant_id']),
            playerId: is_string($row['player_id']) ? strtolower($row['player_id']) : null,
            name: $row['name'] ?? '',
            came: (bool) $row['came'],
            finished: (bool) $row['finished'],
            unofficial: (bool) $row['unofficial'],
        ), $rows);

        usort($people, static fn (OnlineGiveawayPoolPerson $a, OnlineGiveawayPoolPerson $b): int => strcmp($a->participantId, $b->participantId));

        return $people;
    }
}
