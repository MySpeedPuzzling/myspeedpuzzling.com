<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Query\GetLeagueParticipantNames;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A refused team write of the teams page in the organiser's words (`league_link.errors.*`): one person on two teams of
 * one division names the people (TWO_TEAMS_IN_DIVISION - only those of nights the viewer edits), a taken ticket names the ticket.
 */
readonly final class LeagueTeamRefusals
{
    public function __construct(
        private TranslatorInterface $translator,
        private GetLeagueParticipantNames $getLeagueParticipantNames,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private LeagueRoundRights $leagueRoundRights,
        private LeagueWords $leagueWords,
        private GetLeaguePublicHead $getLeaguePublicHead,
    ) {
    }

    /**
     * @param string $leagueId whose word for a date of the season a refusal says (moving-divisions.md Part 4)
     */
    public function message(LeagueInputRefused|LeagueExternalIdTaken|LeagueLinkRefused|LeagueEntrantNotFound $refused, string $leagueId): string
    {
        return match (true) {
            $refused instanceof LeagueExternalIdTaken => $this->translator->trans('league_link.errors.ticket_taken', ['%ticket%' => $refused->externalId]),
            $refused instanceof LeagueLinkRefused => $this->leagueWords->trans('league_link.errors.' . $refused->reason, $this->getLeaguePublicHead->byId($leagueId)->seasonWord, [
                '%names%' => $this->names($refused->participantIds, $leagueId),
            ]),
            $refused instanceof LeagueEntrantNotFound => $this->translator->trans('league_link.errors.team_not_found'),
            default => $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => League::MAX_ENTRANTS]),
        };
    }

    /**
     * The people a league write reported back, named only from events whose people the viewer may see (like the teams
     * page's maskLinks()) - a person of another organiser's night is counted, never named.
     *
     * @param list<string> $participantIds
     */
    public function names(array $participantIds, string $leagueId): string
    {
        $viewerPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $names = [];
        $others = 0;

        foreach ($this->getLeagueParticipantNames->withEvents($participantIds) as $row) {
            if ($this->leagueRoundRights->mayNamePeopleOf($viewerPlayerId, $leagueId, $row['competition_id'])) {
                $names[] = $row['name'];
            } else {
                $others++;
            }
        }

        if ($others > 0) {
            $names[] = $this->translator->trans('league_link.errors.others_elsewhere', ['%count%' => $others]);
        }

        return implode(', ', $names);
    }
}
