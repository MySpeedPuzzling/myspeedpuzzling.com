<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\ParticipantSource;

/**
 * The one "partner of a join-link pair/team" rule (docs/features/online-competitions/join-link.md §3.4): a row the join
 * link created (`source = join_link`) that sits in a team of a round as a member who is not that team's captain - a
 * partner the joiner typed by name or picked. Such a team competes on the captain's phone with the captain's personal
 * link, the only one it has; the partners get a claim link or a request, never a personal link of their own. Giving them
 * one would turn the team's welcome text from "this link is the team's only one" into "everyone has a link"
 * (OnlineRoundState `team.everyoneHasLink`). The joiner of a solo round, and the captain, are not partners.
 *
 * sql() for raw SQL readers (GetOnlineLinks), DQL in CompetitionParticipantRepository::goingWithoutOnlineToken().
 */
final class OnlineJoinLinkPartner
{
    public static function sql(string $participantAlias): string
    {
        $joinLink = ParticipantSource::JoinLink->value;

        return <<<SQL
({$participantAlias}.source = '{$joinLink}' AND EXISTS (
    SELECT 1
    FROM competition_participant_round partner_round
    INNER JOIN competition_team partner_team ON partner_team.id = partner_round.team_id
    WHERE partner_round.participant_id = {$participantAlias}.id
        AND partner_team.online_captain_round_id IS DISTINCT FROM partner_round.id
))
SQL;
    }
}
