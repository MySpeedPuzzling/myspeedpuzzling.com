<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Query\GetLeagueManagerRounds;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * May enter the results of ONE round (subject = the CompetitionRound) in the live entry: everybody with
 * COMPETITION_RESULTS_ENTRY on its event (organisers, referees), and the managers of a league holding the round
 * (GetLeagueManagerRounds, docs/features/leagues/managers.md). Whatever is about the event as a whole asks
 * COMPETITION_RESULTS_ENTRY or COMPETITION_EDIT, which a league manager never passes.
 *
 * @extends Voter<string, CompetitionRound>
 */
final class RoundResultsEntryVoter extends Voter
{
    public const string ROUND_RESULTS_ENTRY = 'ROUND_RESULTS_ENTRY';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetCompetitionPermissions $getCompetitionPermissions,
        private readonly GetLeagueManagerRounds $getLeagueManagerRounds,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ROUND_RESULTS_ENTRY && $subject instanceof CompetitionRound;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, null|Vote $vote = null): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return false;
        }

        return $profile->isAdmin === true
            || $this->getCompetitionPermissions->forPlayer($profile->playerId)->canEnterResults($subject->competition->id->toString())
            || $this->getLeagueManagerRounds->forPlayer($profile->playerId)->hasRound($subject->id->toString());
    }
}
