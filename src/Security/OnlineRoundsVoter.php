<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * May set up and run online timing of the competition (subject = competition id, docs/features/online-competitions/):
 * every organiser of the event - an alias of COMPETITION_EDIT since the flag ONLINE_ROUNDS_FOR_ORGANISERS was retired
 * (2026-12-09, join-link.md D1). Kept as its own attribute so the online pages name what they guard.
 *
 * @extends Voter<string, string>
 */
final class OnlineRoundsVoter extends Voter
{
    public const string ONLINE_ROUNDS_MANAGE = 'ONLINE_ROUNDS_MANAGE';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ONLINE_ROUNDS_MANAGE && is_string($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, null|Vote $vote = null): bool
    {
        return $this->accessDecisionManager->decide($token, [CompetitionEditVoter::COMPETITION_EDIT], $subject);
    }
}
