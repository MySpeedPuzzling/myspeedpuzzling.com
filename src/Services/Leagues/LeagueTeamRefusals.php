<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Query\GetLeagueParticipantNames;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A refused team write of the teams page in the organiser's words (`league_link.errors.*`): one person on two teams of
 * one division names the people (TWO_TEAMS_IN_DIVISION), a taken ticket names the ticket.
 */
readonly final class LeagueTeamRefusals
{
    public function __construct(
        private TranslatorInterface $translator,
        private GetLeagueParticipantNames $getLeagueParticipantNames,
    ) {
    }

    public function message(LeagueInputRefused|LeagueExternalIdTaken|LeagueLinkRefused|LeagueEntrantNotFound $refused): string
    {
        return match (true) {
            $refused instanceof LeagueExternalIdTaken => $this->translator->trans('league_link.errors.ticket_taken', ['%ticket%' => $refused->externalId]),
            $refused instanceof LeagueLinkRefused => $this->translator->trans('league_link.errors.' . $refused->reason, [
                '%names%' => implode(', ', $this->getLeagueParticipantNames->byIds($refused->participantIds)),
            ]),
            $refused instanceof LeagueEntrantNotFound => $this->translator->trans('league_link.errors.team_not_found'),
            default => $this->translator->trans('league_manage.errors.' . $refused->reason, ['%max%' => League::MAX_ENTRANTS]),
        };
    }
}
