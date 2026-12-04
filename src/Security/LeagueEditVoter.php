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
 * (LeagueRounds). docs/features/leagues/README.md "Permissions".
 *
 * @extends Voter<string, string>
 */
final class LeagueEditVoter extends Voter
{
    public const string LEAGUE_EDIT = 'LEAGUE_EDIT';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
        private readonly LeagueRepository $leagueRepository,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::LEAGUE_EDIT && is_string($subject);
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

        if ($league->series !== null) {
            return $permissions->canEditSeries($league->series->id->toString());
        }

        return $league->organization !== null && $permissions->canEditOrganization($league->organization->id->toString());
    }
}
