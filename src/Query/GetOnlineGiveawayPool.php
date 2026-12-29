<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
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
 * - **each person once**: a player with several rows of the event is one person - the lowest row id stands for them
 *   (the id a draw stores, the name), and what any of their going rows did counts (came / finished / unofficial).
 *
 * Each person comes with `came` (checked in at the venue, or a phone of theirs took part in an online round of the event
 * - an `online_entry` of their entry or, in a pair/team, of their team's) and `finished` (an official finished time in a
 * round of the event - their own entry's or their pair's/team's) and `unofficial` (an accepted unofficial result naming
 * their row - part H; a sender not on the list has no row and is never drawn), and `offlineOnly`: an official result
 * solved offline (`result_solved_offline_at`, so never before its round is over) and no round of the event taken part in
 * live (LiveOnlineEntry::tookPartCondition(), or a result without the mark) - a check-in or a link opened is none. OnlineGiveawayPoolRule applies the giveaway's pool,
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
        $notKeptOut = self::notKeptOutSql('cp');
        // A solve recorded in advance is no coming - and nobody may tell from the pool that there is one (venue-parts.md §7)
        $ownLive = LiveOnlineEntry::condition('oe');
        $mateLive = LiveOnlineEntry::condition('mate_entry');
        $ownPart = LiveOnlineEntry::tookPartCondition('oe', 'r');
        $matePart = LiveOnlineEntry::tookPartCondition('mate_entry', 'r');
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
, rows AS (
SELECT
    COALESCE(cp.player_id::text, cp.id::text) AS person,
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
                  EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id AND {$ownLive})
                  OR (cpr.team_id IS NOT NULL AND EXISTS (
                      SELECT 1 FROM competition_participant_round mate INNER JOIN online_entry mate_entry ON mate_entry.entry_id = mate.id
                      WHERE mate.team_id = cpr.team_id AND {$mateLive}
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
          AND (cpr.result_solved_offline_at IS NOT NULL OR t.result_solved_offline_at IS NOT NULL)
    ) AS solved_offline,
    EXISTS (
        SELECT 1
        FROM competition_participant_round cpr
        INNER JOIN competition_round r ON r.id = cpr.round_id AND r.competition_id = cp.competition_id
        LEFT JOIN competition_team t ON t.id = cpr.team_id
        WHERE cpr.participant_id = cp.id
          AND cpr.result_solved_offline_at IS NULL
          AND t.result_solved_offline_at IS NULL
          AND (
              COALESCE(cpr.result_seconds, cpr.result_pieces_placed, t.result_seconds, t.result_pieces_placed) IS NOT NULL
              OR EXISTS (SELECT 1 FROM online_entry oe WHERE oe.entry_id = cpr.id AND {$ownPart})
              OR (cpr.team_id IS NOT NULL AND EXISTS (
                  SELECT 1 FROM competition_participant_round mate INNER JOIN online_entry mate_entry ON mate_entry.entry_id = mate.id
                  WHERE mate.team_id = cpr.team_id AND {$matePart}
              ))
          )
    ) AS took_part_live,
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
  AND {$notKeptOut}
)
-- One line per person: the lowest row stands for them (its id and name), the flags of any of their rows count
SELECT
    (array_agg(participant_id ORDER BY participant_id))[1] AS participant_id,
    (array_agg(player_id ORDER BY participant_id))[1] AS player_id,
    (array_agg(name ORDER BY participant_id))[1] AS name,
    bool_or(came) AS came,
    bool_or(finished) AS finished,
    bool_or(unofficial) AS unofficial,
    bool_or(solved_offline) AND NOT bool_or(took_part_live) AS offline_only
FROM rows
GROUP BY person
SQL;

        /** @var list<array{participant_id: string, player_id: null|string, name: null|string, came: bool, finished: bool, unofficial: bool, offline_only: bool}> $rows */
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
            offlineOnly: (bool) $row['offline_only'],
        ), $rows);

        usort($people, static fn (OnlineGiveawayPoolPerson $a, OnlineGiveawayPoolPerson $b): int => strcmp($a->participantId, $b->participantId));

        return $people;
    }

    /**
     * Which of these winners are out of the event's giveaways now (venue-parts.md §6 "Rules"): their row was taken off the
     * list or waits on the waitlist, or a host kept the person out of the venue (an active LiveVideoBan of any of their
     * rows or of their player) since the draw. Such a win is not chosen any more - hosts draw another one instead.
     *
     * @param list<string> $participantIds
     * @return array<string, true> participant id (lower case) => true, for the ones out
     */
    public function outOfGiveaways(string $competitionId, array $participantIds, DateTimeImmutable $now): array
    {
        $participantIds = array_values(array_unique(array_map(strtolower(...), array_filter($participantIds, static fn (string $id): bool => Uuid::isValid($id)))));

        if (!Uuid::isValid($competitionId) || $participantIds === []) {
            return [];
        }

        $going = CompetitionParticipantGoing::sql('cp');
        $notKeptOut = self::notKeptOutSql('cp');

        /** @var list<string> $in */
        $in = $this->database->fetchFirstColumn(
            <<<SQL
SELECT cp.id::text
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
  AND cp.id IN (:ids)
  AND {$going}
  AND {$notKeptOut}
SQL,
            ['competitionId' => strtolower($competitionId), 'ids' => $participantIds, 'now' => $now->format('Y-m-d H:i:s')],
            ['ids' => ArrayParameterType::STRING],
        );
        $in = array_fill_keys(array_map(strtolower(...), $in), true);
        $out = [];

        foreach ($participantIds as $id) {
            if (!isset($in[$id])) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * Not kept out of the event's venue: no active LiveVideoBan of the row, of the row's player, or of another row of the
     * same player (a host takes a person out, whichever row they came by). Needs `:now`.
     */
    private static function notKeptOutSql(string $alias): string
    {
        return <<<SQL
NOT EXISTS (
      SELECT 1 FROM live_video_ban ban
      LEFT JOIN competition_participant banned_row ON banned_row.id = ban.participant_id
      WHERE ban.competition_id = {$alias}.competition_id
        AND (
            ban.participant_id = {$alias}.id
            OR ({$alias}.player_id IS NOT NULL AND (ban.player_id = {$alias}.player_id OR banned_row.player_id = {$alias}.player_id))
        )
        AND (ban.until IS NULL OR ban.until > :now)
  )
SQL;
    }
}
