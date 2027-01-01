<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * What the participants of an event answered to "may other puzzlers see your camera while you puzzle?"
 * (docs/features/online-competitions/call-while-puzzling.md) in its rounds that show cameras while people puzzle - a common
 * table expression of GetOnlinePeople::directory(), nothing for a round without the setting.
 *
 * The answer is a mark in `consent.given`: `{"puzzlers": true|false, "since": <ms>}`, `since` = the moment the setting was
 * turned on, as the page had it - an answer to an earlier time it was on is none.
 *
 * - `shown`: they said yes, and nothing since says no. A yes counts only when it is newer than every no on the phone's clock
 *   and did not reach the server before one (phones send late): in doubt it is a no;
 * - `no`: the last word is no;
 * - `kept_back`: yes, but somebody the camera films withdrew their media consent or is kept out by a ban - one phone films
 *   the whole table of a pair or team. Nobody is told who.
 *
 * No row = not answered, which counts as no. A pair or team has one answer, its online entry's: a row for every member (more
 * than one where its captain changed - the reader takes the last in descending order, so any other than `shown` wins).
 */
final readonly class OnlineCallsAnswers
{
    public const string SHOWN = 'shown';
    public const string NO = 'no';
    public const string KEPT_BACK = 'kept_back';

    /**
     * @param array{calls: array<array-key, string>, ...} $person a row of GetOnlinePeople::directory()
     */
    public static function isShown(array $person, string $roundId): bool
    {
        return ($person['calls'][strtolower($roundId)] ?? null) === self::SHOWN;
    }

    /**
     * Columns participant_id, round_id, answer. Parameters `:competitionId`, `:now` (UTC)
     */
    public static function sql(): string
    {
        $shown = self::SHOWN;
        $no = self::NO;
        $keptBack = self::KEPT_BACK;

        return <<<SQL
SELECT member.participant_id, member.round_id, CASE
    WHEN answered.is_yes IS NOT TRUE THEN '{$no}'
    WHEN EXISTS (
        SELECT 1
        FROM competition_participant_round filmed_round
        INNER JOIN competition_participant filmed ON filmed.id = filmed_round.participant_id
        WHERE (filmed_round.id = holder.id OR (holder.team_id IS NOT NULL AND filmed_round.team_id = holder.team_id AND filmed_round.round_id = holder.round_id))
          AND (
              filmed.online_media_consent_withdrawn_at IS NOT NULL
              OR EXISTS (
                  SELECT 1 FROM live_video_ban ban
                  WHERE ban.competition_id = filmed.competition_id
                    AND (ban.until IS NULL OR ban.until > :now)
                    AND (ban.participant_id = filmed.id OR (filmed.player_id IS NOT NULL AND ban.player_id = filmed.player_id))
              )
          )
    ) THEN '{$keptBack}'
    ELSE '{$shown}'
END AS answer
FROM competition_round calls_round
INNER JOIN online_round setting ON setting.round_id = calls_round.id AND setting.calls_while_puzzling <> 'nobody'
INNER JOIN competition_participant_round holder ON holder.round_id = calls_round.id
INNER JOIN online_entry entry ON entry.entry_id = holder.id
INNER JOIN LATERAL (
    SELECT
        MAX(said.client_ms) FILTER (WHERE said.puzzlers = 'true') > COALESCE(MAX(said.client_ms) FILTER (WHERE said.puzzlers = 'false'), 0)
        AND MAX(said.received_at_ms) FILTER (WHERE said.puzzlers = 'true') >= COALESCE(MAX(said.received_at_ms) FILTER (WHERE said.puzzlers = 'false'), 0) AS is_yes
    FROM (
        SELECT event.client_ms, event.received_at_ms, event.payload ->> 'puzzlers' AS puzzlers
        FROM online_entry_event event
        WHERE event.online_entry_id = entry.id
          AND event.type = 'consent.given'
          AND event.payload ->> 'puzzlers' IN ('true', 'false')
          AND event.payload ->> 'since' = (EXTRACT(EPOCH FROM setting.calls_while_puzzling_since) * 1000)::bigint::text
    ) said
    HAVING COUNT(*) > 0
) answered ON true
INNER JOIN competition_participant_round member
    ON member.id = holder.id OR (holder.team_id IS NOT NULL AND member.team_id = holder.team_id AND member.round_id = holder.round_id)
WHERE calls_round.competition_id = :competitionId
SQL;
    }
}
