<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who manages a league (subject = the league id): admins, and whoever can edit its home - the series' team
 * (COMPETITION_SERIES_EDIT) or the organization's team (ORGANIZATION_EDIT, which covers everything under it). Adding a
 * round of an event also needs COMPETITION_EDIT on that event - the league's round writes check it themselves
 * (LeagueRounds). LEAGUE_DELETE is narrower - admins and the home's owner only, the same people who may delete the home
 * itself (COMPETITION_SERIES_DELETE / ORGANIZATION_DELETE). docs/features/leagues/README.md "Permissions".
 *
 * @extends Voter<string, string>
 */
final class LeagueEditVoter extends Voter
{
    public const string LEAGUE_EDIT = 'LEAGUE_EDIT';
    public const string LEAGUE_DELETE = 'LEAGUE_DELETE';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
        private readonly LeagueRepository $leagueRepository,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($attribute === self::LEAGUE_EDIT || $attribute === self::LEAGUE_DELETE) && is_string($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, null|Vote $vote = null): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return false;
        }

        $league = $this->leagueRepository->find($subject);

        if ($league === null) {
            return false;
        }

        if ($profile->isAdmin === true) {
            return true;
        }

        $permissions = $this->getCompetitionPermissions->forPlayer($profile->playerId);

        if ($attribute === self::LEAGUE_DELETE) {
            if ($league->series !== null) {
                return $permissions->canDeleteSeries($league->series->id->toString());
            }

            return $league->organization !== null && $permissions->canDeleteOrganization($league->organization->id->toString());
        }

        if ($league->series !== null) {
            return $permissions->canEditSeries($league->series->id->toString());
        }

        return $league->organization !== null && $permissions->canEditOrganization($league->organization->id->toString());
    }
}
