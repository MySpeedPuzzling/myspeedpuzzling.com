<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * An organization's collection (docs/features/collections/organization-collections.md O5, O23), asked for the Collection:
 * - ORGANIZATION_COLLECTION_LOOK_AFTER: lend, take back, edit its look - the organization's team, or a librarian of this
 *   very collection;
 * - ORGANIZATION_COLLECTION_GOVERN: choose its librarians and who can see it - the team alone.
 *
 * Never granted for a player's own collection, and admins are not the team here. The rule itself is CollectionAccess's.
 *
 * @extends Voter<string, Collection>
 */
final class CollectionVoter extends Voter
{
    public const string LOOK_AFTER = 'ORGANIZATION_COLLECTION_LOOK_AFTER';
    public const string GOVERN = 'ORGANIZATION_COLLECTION_GOVERN';

    public function __construct(
        private readonly CollectionAccess $collectionAccess,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::LOOK_AFTER, self::GOVERN], true) && $subject instanceof Collection;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, null|Vote $vote = null): bool
    {
        $organizationId = $subject->organization?->id->toString();

        return $attribute === self::GOVERN
            ? $this->collectionAccess->isTeam($organizationId)
            : $this->collectionAccess->looksAfter($subject->id->toString(), $organizationId);
    }
}
